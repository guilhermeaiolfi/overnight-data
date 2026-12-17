<?php

declare(strict_types=1);

namespace Tests\ON\Data\Repository;

use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushObserverInterface;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Session;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Repository\CollectionWriter;
use ON\Data\Repository\QueryScopePlanner;
use ON\Data\Repository\WriteValidatorInterface;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Support\SimpleServiceResolver;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;
use Throwable;

/**
 * Regression tests for Audit Finding (5):
 * - Post-commit observer failures (afterCommit and endFlush) must NOT trigger rollback cleanup
 *   for already-committed artifacts
 * - Actual pre-commit / in-transaction failures MUST trigger rollback cleanup and preserve
 *   the original error even if observer::endFlush() also throws
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class PostCommitObserverFailureTest extends TestCase
{
	public function testPostCommitObserverAfterCommitFailureDoesNotTriggerRollbackCleanup(): void
	{
		[$db, $posts, $writer, $artifactLog, $planner] = $this->fixture();

		$observer = new ConfigurableFailingObserver(failAfterCommit: new RuntimeException('observer afterCommit failed'));
		$session = $db->database->session($observer);
		$row = $this->stagePost($session, $posts, 'Committed1');
		$context = new OperationContext($posts, Action::Create, data: ['title' => 'Committed1']);

		try {
			$writer->flush($session, $planner->planForWrite(ScopeSet::empty(), $context));
			self::fail('Expected observer afterCommit error.');
		} catch (RuntimeException $error) {
			self::assertSame('observer afterCommit failed', $error->getMessage());
		}
		unset($row);

		// Row IS committed in SQLite AND committed artifact was NOT deleted by rollback cleanup!
		self::assertSame(1, $this->postCount($db));
		self::assertSame(['staged', 'committed'], $artifactLog->events);
		self::assertSame(0, $artifactLog->rollbackCount);
	}

	public function testPostCommitObserverEndFlushFailureDoesNotTriggerRollbackCleanup(): void
	{
		[$db, $posts, $writer, $artifactLog, $planner] = $this->fixture();

		$observer = new ConfigurableFailingObserver(failEndFlush: new RuntimeException('observer endFlush failed'));
		$session = $db->database->session($observer);
		$row = $this->stagePost($session, $posts, 'Committed2');
		$context = new OperationContext($posts, Action::Create, data: ['title' => 'Committed2']);

		try {
			$writer->flush($session, $planner->planForWrite(ScopeSet::empty(), $context));
			self::fail('Expected observer endFlush error.');
		} catch (RuntimeException $error) {
			self::assertSame('observer endFlush failed', $error->getMessage());
		}
		unset($row);

		// Row IS committed in SQLite AND committed artifact was NOT deleted by rollback cleanup!
		self::assertSame(1, $this->postCount($db));
		self::assertSame(['staged', 'committed'], $artifactLog->events);
		self::assertSame(0, $artifactLog->rollbackCount);
	}

	public function testPostCommitAfterCommitAndEndFlushBothFailingPreservesAfterCommitErrorWithoutRollback(): void
	{
		[$db, $posts, $writer, $artifactLog, $planner] = $this->fixture();

		$observer = new ConfigurableFailingObserver(
			failAfterCommit: new RuntimeException('primary afterCommit error'),
			failEndFlush: new RuntimeException('secondary endFlush error'),
		);
		$session = $db->database->session($observer);
		$row = $this->stagePost($session, $posts, 'Committed3');
		$context = new OperationContext($posts, Action::Create, data: ['title' => 'Committed3']);

		try {
			$writer->flush($session, $planner->planForWrite(ScopeSet::empty(), $context));
			self::fail('Expected primary afterCommit error.');
		} catch (RuntimeException $error) {
			self::assertSame('primary afterCommit error', $error->getMessage());
		}
		unset($row);

		self::assertSame(1, $this->postCount($db));
		self::assertSame(0, $artifactLog->rollbackCount);
	}

	public function testInTransactionFailureRunsRollbackCleanupAndPreservesOriginalErrorEvenWhenEndFlushThrows(): void
	{
		[$db, $posts, $writer, $artifactLog, $planner] = $this->fixture();

		$observer = new ConfigurableFailingObserver(
			failEndFlush: new RuntimeException('secondary endFlush noise'),
		);
		$validator = new class () implements WriteValidatorInterface {
			public function validateDraft(FlushDraft $draft): void
			{
			}

			public function validateFlushResult(FlushResult $result): void
			{
				throw new RuntimeException('original beforeCommit validation failure');
			}
		};

		$session = $db->database->session($observer);
		$row = $this->stagePost($session, $posts, 'RolledBack');
		$context = new OperationContext($posts, Action::Create, data: ['title' => 'RolledBack']);

		try {
			$writer->flush($session, $planner->planForWrite(ScopeSet::empty(), $context), validator: $validator);
			self::fail('Expected original beforeCommit validation failure.');
		} catch (RuntimeException $error) {
			// Original error MUST NOT be masked by secondary endFlush() exception!
			self::assertSame('original beforeCommit validation failure', $error->getMessage());
		}
		unset($row);

		// Transaction rolled back AND rollback cleanup ran with the original error!
		self::assertSame(0, $this->postCount($db));
		self::assertSame(2, $artifactLog->rollbackCount);
		self::assertSame([
			'staged',
			'rollback:collection:original beforeCommit validation failure',
			'rollback:registry:original beforeCommit validation failure',
		], $artifactLog->events);
	}

	/**
	 * @return array{0: SqliteMemoryHarness, 1: CollectionInterface, 2: CollectionWriter, 3: ArtifactCleanupLog}
	 */
	private function fixture(): array
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');

		$artifactLog = new ArtifactCleanupLog();
		$services = new SimpleServiceResolver();
		$services->instance(ArtifactCleanupBehavior::class, new ArtifactCleanupBehavior($artifactLog));
		$services->instance(ArtifactCleanupRegistryBehavior::class, new ArtifactCleanupRegistryBehavior($artifactLog));

		$definitions = new Definitions();
		$definitions->use(ArtifactCleanupRegistryBehavior::class);
		$definitions->collection('posts')->policy(AllowAllPolicy::class)
			->use(ArtifactCleanupBehavior::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();

		$registry = $definitions->build($services);
		$posts = $registry->getCollection('posts');
		self::assertInstanceOf(CollectionInterface::class, $posts);

		$policies = new PolicyResolver($services);
		$behaviors = new BehaviorResolver($services);
		$writer = new CollectionWriter(new PolicyGate($policies), $behaviors);

		return [$db, $posts, $writer, $artifactLog, new QueryScopePlanner($behaviors, $policies)];
	}

	private function stagePost(Session $session, CollectionInterface $posts, string $title): object
	{
		$schema = new RepresentationSchema($posts);
		$schema->addField(new RepresentationFieldSchema('title', $posts, 'title'));
		$row = (object) ['title' => $title];
		$session->create($row, $schema);

		return $row;
	}

	private function postCount(SqliteMemoryHarness $db): int
	{
		$pdo = $db->connection->nativeDriver();
		self::assertInstanceOf(PDO::class, $pdo);

		return (int) $pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn();
	}
}

final class ArtifactCleanupLog
{
	/** @var list<string> */
	public array $events = [];

	public int $rollbackCount = 0;
}

final class ArtifactCleanupBehavior extends Behavior
{
	public function __construct(private readonly ArtifactCleanupLog $log)
	{
	}

	public function beforeFlush(Session $session, OperationContext $context, array $registrations): void
	{
		$this->log->events[] = 'staged';
	}

	public function afterFlushCommit(FlushResult $result, OperationContext $context, array $registrations): void
	{
		$this->log->events[] = 'committed';
	}

	public function afterFlushRollback(Throwable $exception, OperationContext $context, array $registrations): void
	{
		++$this->log->rollbackCount;
		$this->log->events[] = 'rollback:collection:' . $exception->getMessage();
	}
}

final class ArtifactCleanupRegistryBehavior extends RegistryBehavior
{
	public function __construct(private readonly ArtifactCleanupLog $log)
	{
	}

	public function afterFlushRollback(Throwable $exception, OperationContext $context, array $options): void
	{
		++$this->log->rollbackCount;
		$this->log->events[] = 'rollback:registry:' . $exception->getMessage();
	}
}

final readonly class ConfigurableFailingObserver implements FlushObserverInterface
{
	public function __construct(
		private ?Throwable $failAfterCommit = null,
		private ?Throwable $failEndFlush = null,
	) {
	}

	public function beginFlush(?string $label = null): void
	{
	}

	public function recordExecutedWrite(ExecutedWrite $write): void
	{
	}

	public function afterCommit(FlushResult $result, ?string $label = null): void
	{
		if ($this->failAfterCommit !== null) {
			throw $this->failAfterCommit;
		}
	}

	public function endFlush(): void
	{
		if ($this->failEndFlush !== null) {
			throw $this->failEndFlush;
		}
	}
}
