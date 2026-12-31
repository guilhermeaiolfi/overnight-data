<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use Closure;
use DateTimeImmutable;
use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\DatabaseGenerator;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Registry;
use ON\Data\Operation\Execution;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Execution\FlushExecutor;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Execution\PostCommitException;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Hook\FailureHook;
use ON\Data\ORM\Hook\FinishHook;
use ON\Data\ORM\Hook\FlushHook;
use ON\Data\ORM\Hook\FlushStatus;
use ON\Data\ORM\Hook\HookScope;
use ON\Data\ORM\Hook\OutcomeHook;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Hook\SyncHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Record\Record;
use ON\Data\Support\SimpleServiceResolver;
use ON\Database\ConnectionInterface;
use ON\Database\Database;
use ON\Database\Exception\TransactionException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

#[RequiresPhpExtension('pdo_sqlite')]
final class FlushTransactionTest extends TestCase
{
	public function testMetadataCrossesUnrelatedHookSubjectsAndExpiresBetweenFlushes(): void
	{
		[, $registry, $session] = $this->fixture();
		$session->create(['title' => 'test'], $registry->getCollection('posts'));
		$messages = [];
		$finished = [];
		$session->on(FlushHook::Before, static function (DateTimeImmutable $now, HookScope $scope): Closure {
			self::assertNull($scope->getMetadata('trace'));
			$scope->metadata('trace', 'started');

			return static function (DateTimeImmutable $now, HookScope $scope): void {
				$scope->metadata('trace', $scope->getMetadata('trace') . ' flush');
			};
		});
		$session->forCollection('posts')->on(SyncHook::After, static function (array $changes, HookScope $scope): void {
			self::assertSame('started flush', $scope->getMetadata('trace'));
			$scope->metadata('trace', 'synced');
		});
		$points = [
			PlanHook::Plan, CommandHook::Enrich, CommandHook::BeforeExecute, ExecutionHook::After,
			ReportHook::BeforeCommit, ReportHook::BeforeReconciliation, ReportHook::AfterReconciliation, ReportHook::Committed,
		];
		foreach ($points as $point) {
			$session->on($point, static function (mixed $subject, HookScope $scope) use ($point, &$messages): void {
				$messages[] = $scope->getMetadata('trace');
				$scope->metadata('trace', $point);
			});
		}
		$session->on(CommandHook::Enrich, static function (Command $command, HookScope $scope): void {
			$scope->metadata('trace', 'one command', subject: $command);
		});
		$session->on(ExecutionHook::After, static function (Outcome $outcome, HookScope $scope): void {
			self::assertSame('one command', $scope->getMetadata('trace', subject: $outcome->command));
			self::assertSame('missing', $scope->getMetadata('trace', 'missing', subject: $outcome));
		});
		$session->on(FinishHook::Finished, static function (bool $committed, FlushStatus $scope) use (&$finished, &$messages, &$retained): void {
			$messages[] = $scope->getMetadata('trace');
			$finished[] = [$committed, $scope->getError(), $scope->getStage(), count($scope->getOutcomes())];
			$retained = $scope;
		});

		self::assertTrue($session->flush());
		self::assertSame(['synced', ...$points], $messages);
		$messages = [];
		self::assertTrue($session->flush());
		self::assertSame(['started flush'], $messages);
		self::assertSame([[true, null, null, 1], [false, null, null, 0]], $finished);

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('Hook scope has expired.');
		$retained->getMetadata('trace');
	}

	#[TestWith(['before_flush'])]
	#[TestWith(['before_commit'])]
	#[TestWith(['post_commit'])]
	public function testFailureAndFinishShareMetadataOnlyUntilRetry(string $stage): void
	{
		[, $registry, $session] = $this->fixture();
		$session->create(['title' => 'test'], $registry->getCollection('posts'));
		$failure = new RuntimeException('failed');
		$events = [];
		$session->on(FlushHook::Before, static function (DateTimeImmutable $now, HookScope $scope): void {
			self::assertSame('missing', $scope->getMetadata('message', 'missing'));
			$scope->metadata('message', 'started');
		});
		$point = match ($stage) {
			'before_flush' => FlushHook::Before,
			'before_commit' => ReportHook::BeforeCommit,
			'post_commit' => ReportHook::Committed,
		};
		$failed = false;
		$session->on($point, static function () use (&$failed, $failure): void {
			if (! $failed) {
				$failed = true;

				throw $failure;
			}
		});
		$session->on(OutcomeHook::RolledBack, static function (Throwable $cause, FlushStatus $scope) use (&$events): void {
			$events[] = [$scope->getMetadata('message'), $scope->getStage(), $cause];
			$scope->metadata('message', 'rolled back');
		});
		$session->on(FailureHook::Failed, static function (Throwable $cause, FlushStatus $scope) use (&$events): void {
			$events[] = [$scope->getMetadata('message'), $scope->getStage(), $cause];
			$scope->metadata('message', 'reported');
		});
		$session->on(FinishHook::Finished, static function (bool $committed, FlushStatus $scope) use (&$events): void {
			$events[] = [$scope->getMetadata('message'), $scope->getStage(), $scope->getError(), $committed];
		});

		try {
			$session->flush();
			self::fail('Expected hook failure.');
		} catch (RuntimeException $error) {
			self::assertSame($failure, $error instanceof PostCommitException ? $error->getPrevious() : $error);
		}
		$expected = [['started', $stage, $failure]];
		if ($stage === 'before_commit') {
			$expected[] = ['rolled back', $stage, $failure];
		}
		$expected[] = ['reported', $stage, $failure, $stage === 'post_commit'];
		self::assertSame($expected, $events);

		$events = [];
		self::assertTrue($session->flush());
		self::assertSame([['started', null, null, $stage !== 'post_commit']], $events);
	}

	/** @return iterable<string, array{string, int}> */
	public static function indeterminateCommitFailures(): iterable
	{
		yield 'TX-001 lost confirmation' => ['lost confirmation', 1];
		yield 'TX-005 commit returns false after writing' => ['false after commit', 1];
		yield 'TX-006 rollback failure preserves commit failure' => ['rollback failure', 0];
	}

	#[DataProvider('indeterminateCommitFailures')]
	public function testIndeterminateCommitBlocksReplayBeforeFailureHooks(string $mode, int $committedRows): void
	{
		$pdo = new FlushTransactionPdo('sqlite::memory:');
		$pdo->mode = $mode;
		[$database, $registry, $session] = $this->fixture($pdo);
		$intent = $session->create(['title' => 'test'], $registry->getCollection('posts'));
		$events = [];
		$session->on(FlushHook::Before, static function (DateTimeImmutable $now, HookScope $scope) use (&$events): void {
			$scope->metadata('message', 'started');
			$events[] = 'Before';
		});
		$session->on(OutcomeHook::RolledBack, static function () use (&$events): void {
			$events[] = 'RolledBack';
		});
		$session->on(OutcomeHook::Indeterminate, static function (Throwable $cause, FlushStatus $scope) use (&$events): void {
			$events[] = 'Indeterminate ' . $scope->getMetadata('message');
		});
		$reportedFailure = null;
		$blockedInFailed = null;
		$session->on(FailureHook::Failed, static function (Throwable $cause, FlushStatus $status) use ($session, &$events, &$reportedFailure, &$blockedInFailed): void {
			$events[] = 'Failed ' . $status->getStage();
			$reportedFailure = $cause;

			try {
				$session->flush();
			} catch (LogicException $blocked) {
				$blockedInFailed = $blocked;
			}
		});
		$session->on(FinishHook::Finished, static function (bool $committed) use (&$events): void {
			$events[] = $committed ? 'Finished committed' : 'Finished';
		});

		try {
			$session->flush();
			self::fail('Expected an indeterminate commit.');
		} catch (TransactionException $failure) {
			self::assertTrue($failure->indeterminate);
			self::assertSame($failure, $reportedFailure);
			if ($mode === 'rollback failure') {
				self::assertSame($pdo->commitFailure, $failure->getPrevious());
				self::assertSame($pdo->rollbackFailure, $failure->rollbackFailure);
				self::assertTrue($pdo->rollbackForFixture());
			} elseif ($mode === 'lost confirmation') {
				self::assertSame($pdo->commitFailure, $failure->getPrevious());
			} else {
				self::assertSame('Database commit was not confirmed.', $failure->getPrevious()?->getMessage());
			}
		}

		self::assertFalse($intent->hasKey());
		self::assertInstanceOf(LogicException::class, $blockedInFailed);
		self::assertStringContainsString('indeterminate', $blockedInFailed->getMessage());
		self::assertReplayBlocked($session);
		self::assertSame(['Before', 'Indeterminate started', 'Failed commit', 'Finished'], $events);
		self::assertSame($committedRows, $this->rowCount($database));
	}

	public function testRefusedCommitWithConfirmedRollbackAllowsRetry(): void
	{
		$pdo = new FlushTransactionPdo('sqlite::memory:');
		$pdo->mode = 'false before commit';
		[$database, $registry, $session] = $this->fixture($pdo);
		$intent = $session->create(['title' => 'test'], $registry->getCollection('posts'));

		$events = [];
		$this->recordFailureEvents($session, $events);

		try {
			$session->flush();
			self::fail('Expected commit to be refused.');
		} catch (TransactionException $failure) {
			self::assertFalse($failure->indeterminate);
			self::assertNull($failure->rollbackFailure);
		}
		self::assertSame(['RolledBack', 'Failed commit', 'Finished'], $events);
		self::assertFalse($pdo->inTransaction());
		self::assertFalse($intent->hasKey());
		self::assertSame(0, $this->rowCount($database));

		$pdo->mode = '';
		self::assertTrue($session->flush());
		self::assertTrue($intent->hasKey());
		self::assertSame(1, $this->rowCount($database));
	}

	/** @return iterable<string, array{bool}> */
	public static function refusedTransactions(): iterable
	{
		yield 'begin refused' => [false];
		yield 'transaction already active' => [true];
	}

	#[DataProvider('refusedTransactions')]
	public function testTransactionRefusedBeforeExecutionAndPublication(bool $alreadyActive): void
	{
		$pdo = new FlushTransactionPdo('sqlite::memory:');
		[$database, $registry, $session] = $this->fixture($pdo);
		$intent = $session->create(['title' => 'test'], $registry->getCollection('posts'));
		$events = [];
		$this->recordFailureEvents($session, $events);
		$session->on(CommandHook::BeforeExecute, static function () use (&$events): void {
			$events[] = 'BeforeExecute';
		});

		if ($alreadyActive) {
			self::assertTrue($pdo->beginTransaction());
			$database->sql("INSERT INTO posts (title) VALUES ('external')");
		} else {
			$pdo->mode = 'begin refused';
		}

		try {
			$session->flush();
			self::fail('Expected the transaction boundary to be refused.');
		} catch (LogicException|TransactionException $failure) {
			if ($alreadyActive) {
				self::assertInstanceOf(LogicException::class, $failure);
				self::assertStringContainsString('top-level transaction', $failure->getMessage());
			} else {
				self::assertInstanceOf(TransactionException::class, $failure);
				self::assertFalse($failure->indeterminate);
			}
		}

		self::assertSame(['Failed execution', 'Finished'], $events);
		self::assertFalse($intent->hasKey());
		self::assertSame($alreadyActive, $pdo->inTransaction());
		self::assertSame($alreadyActive ? 1 : 0, $this->rowCount($database));

		if ($alreadyActive) {
			self::assertTrue($pdo->rollBack());
		}
		$pdo->mode = '';
		self::assertTrue($session->flush());
		self::assertSame(1, $this->rowCount($database));
	}

	public function testConnectionWithUnknownTransactionStateIsRefused(): void
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->expects(self::once())->method('isInTransaction')->willReturn(null);
		$connection->expects(self::never())->method('transaction');
		$database = new Database($connection, Database::sqliteMemory()->dialect());
		$executor = new FlushExecutor($database);

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('top-level transaction');
		$executor->execute(new Attempt(new DateTimeImmutable()));
	}

	/** @return iterable<string, array{CommandHook, list<string>}> */
	public static function commandFailures(): iterable
	{
		yield 'enrichment is planning' => [CommandHook::Enrich, ['RolledBack', 'Failed planning', 'Finished']];
		yield 'BeforeExecute is execution' => [CommandHook::BeforeExecute, ['RolledBack', 'Failed execution', 'Finished']];
	}

	/** @param list<string> $expectedEvents */
	#[DataProvider('commandFailures')]
	public function testReportsCommandFailureStage(CommandHook $phase, array $expectedEvents): void
	{
		[$database, $registry, $session] = $this->fixture();
		$intent = $session->create(['title' => 'test'], $registry->getCollection('posts'));
		$cause = new RuntimeException('command hook failed');
		$events = [];
		$this->recordFailureEvents($session, $events);
		$session->on($phase, static fn () => throw $cause);

		try {
			$session->flush();
			self::fail('Expected a command hook failure.');
		} catch (RuntimeException $failure) {
			self::assertSame($cause, $failure);
		}

		self::assertSame($expectedEvents, $events);
		self::assertFalse($intent->hasKey());
		self::assertSame(0, $this->rowCount($database));
	}

	public function testDeniedScheduledIntentReportsPlanningAndRollsBackPreviousRound(): void
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')->primaryKey('id')->policy(FlushTransactionPolicy::class);
		$posts->field('id', 'int');
		$posts->field('title', 'string');
		$registry = $definitions->build();
		$collection = $registry->getCollection('posts');
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');
		$execution = new Execution(new SimpleServiceResolver(), authorize: true);
		$session = new Session($database, $registry, execution: $execution);
		$intent = $session->create(['title' => 'allowed'], $collection);
		$scheduled = new Record($collection);
		$session->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($scheduled): void {
			$after->schedule(ChangeSet::create($scheduled, causedBy: $outcome)->set('title', 'denied'));
		});
		$events = [];
		$this->recordFailureEvents($session, $events);

		try {
			$session->flush();
			self::fail('Expected the scheduled intent to be denied.');
		} catch (AccessDeniedException) {
			self::assertSame(['RolledBack', 'Failed planning', 'Finished'], $events);
		}

		self::assertFalse($intent->hasKey());
		self::assertFalse($scheduled->hasKey());
		self::assertSame(0, $this->rowCount($database));
	}

	public function testForcedRollbackUsesItsOwnMarkerAndAllowsRetry(): void
	{
		[$database, $registry, $session] = $this->fixture();
		$intent = $session->create(['title' => 'test'], $registry->getCollection('posts'));
		$events = [];
		$this->recordFailureEvents($session, $events);
		$unrelatedFailure = new RuntimeException('Forced rollback.');
		$veto = true;
		$session->on(ReportHook::BeforeCommit, static function () use (&$veto, $unrelatedFailure): void {
			if ($veto) {
				throw $unrelatedFailure;
			}
		});

		try {
			$session->flush(forceRollback: true);
			self::fail('Expected the hook failure to escape.');
		} catch (RuntimeException $failure) {
			self::assertSame($unrelatedFailure, $failure);
		}
		self::assertSame(['RolledBack', 'Failed before_commit', 'Finished'], $events);
		self::assertFalse($intent->hasKey());
		self::assertSame(0, $this->rowCount($database));

		$veto = false;
		$events = [];
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame(['RolledBack', 'Failed rollback', 'Finished'], $events);
		self::assertFalse($database->connection()->isInTransaction());
		self::assertFalse($intent->hasKey());
		self::assertSame(0, $this->rowCount($database));

		self::assertTrue($session->flush());
		self::assertTrue($intent->hasKey());
		self::assertSame(1, $this->rowCount($database));
	}

	public function testForcedRollbackFailureIsIndeterminate(): void
	{
		$pdo = new FlushTransactionPdo('sqlite::memory:');
		$pdo->mode = 'rollback failure';
		[$database, $registry, $session] = $this->fixture($pdo);
		$intent = $session->create(['title' => 'test'], $registry->getCollection('posts'));
		$events = [];
		$this->recordFailureEvents($session, $events);

		try {
			$session->flush(forceRollback: true);
			self::fail('Expected failure to confirm the forced rollback.');
		} catch (TransactionException $failure) {
			self::assertTrue($failure->indeterminate);
			self::assertSame('Forced rollback.', $failure->getPrevious()?->getMessage());
			self::assertSame($pdo->rollbackFailure, $failure->rollbackFailure);
		}

		self::assertSame(['Indeterminate', 'Failed rollback', 'Finished'], $events);
		self::assertFalse($intent->hasKey());
		self::assertReplayBlocked($session);
		self::assertTrue($pdo->rollbackForFixture());
		self::assertSame(0, $this->rowCount($database));
	}

	/** @return iterable<string, array{ReportHook, bool}> */
	public static function reportFailures(): iterable
	{
		yield 'TX-007 BeforeCommit veto' => [ReportHook::BeforeCommit, false];
		yield 'TX-007 BeforeReconciliation failure' => [ReportHook::BeforeReconciliation, true];
		yield 'TX-007 AfterReconciliation failure' => [ReportHook::AfterReconciliation, true];
		yield 'TX-007 Committed report failure' => [ReportHook::Committed, true];
	}

	#[DataProvider('reportFailures')]
	public function testTx007DistinguishesPostCommitFailureFromVeto(ReportHook $phase, bool $committed): void
	{
		[$database, $registry, $session] = $this->fixture();
		$intent = $session->create(['title' => 'tx-007'], $registry->getCollection('posts'));
		$cause = new RuntimeException('same error');
		$events = [];
		$this->recordFailureEvents($session, $events);
		$session->on($phase, static function () use ($database, $committed, $cause): never {
			self::assertSame(! $committed, $database->connection()->isInTransaction());

			throw $cause;
		});

		try {
			$session->flush();
			self::fail('Expected a report hook failure.');
		} catch (RuntimeException $failure) {
			if ($committed) {
				self::assertInstanceOf(PostCommitException::class, $failure);
				self::assertSame($cause, $failure->getPrevious());
				self::assertTrue($failure->reconciled);
			} else {
				self::assertSame($cause, $failure);
			}
		}

		self::assertSame($committed ? ['Failed post_commit', 'Finished committed'] : ['RolledBack', 'Failed before_commit', 'Finished'], $events);
		self::assertSame($committed, $intent->hasKey());
		self::assertSame($committed ? 1 : 0, $this->rowCount($database));
		if ($committed) {
			self::assertTrue($session->flush());
			self::assertSame(1, $this->rowCount($database));
		}
	}

	public function testBulkWritesPublishGeneratedValuesAndDeletionsOnlyAfterCommit(): void
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('title', 'string');
		$posts->field('version', 'int')->generator(DatabaseGenerator::class, when: When::INSERT | When::UPDATE);
		$registry = $definitions->build();
		$collection = $registry->getCollection('posts');
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 0)');
		$database->sql('CREATE TRIGGER posts_insert AFTER INSERT ON posts
			BEGIN UPDATE posts SET version = NEW.id * 10 WHERE id = NEW.id; END');
		$database->sql('CREATE TRIGGER posts_update AFTER UPDATE OF title ON posts
			BEGIN UPDATE posts SET version = OLD.version + NEW.id WHERE id = NEW.id; END');
		$session = new Session($database, $registry);
		$first = $session->create(['id' => 1, 'title' => 'draft'], $collection);
		$second = $session->create(['id' => 2, 'title' => 'draft'], $collection);
		self::assertTrue($session->flush());
		$firstRecord = $first->getInternalRecord();
		$secondRecord = $second->getInternalRecord();
		self::assertSame(10, $firstRecord->getFields()['version']);
		self::assertSame(20, $secondRecord->getFields()['version']);

		$session->bulk($collection)->all()->update(['title' => 'published']);
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame(10, $firstRecord->getFields()['version']);
		self::assertSame(20, $secondRecord->getFields()['version']);
		self::assertTrue($session->flush());
		self::assertSame(11, $session->recordStore->getCurrent($firstRecord)->getFields()['version']);
		self::assertSame(22, $session->recordStore->getCurrent($secondRecord)->getFields()['version']);

		$bulk = $session->bulk($collection);
		$bulk->where($bulk->field('id')->eq(1))->delete();
		self::assertFalse($session->flush(forceRollback: true));
		self::assertFalse($session->recordStore->isDeleted($firstRecord));
		self::assertTrue($session->flush());
		self::assertTrue($session->recordStore->isDeleted($firstRecord));
		self::assertFalse($session->recordStore->isDeleted($secondRecord));
		self::assertSame([['id' => 2, 'title' => 'published', 'version' => 22]], $database->fetchAll('SELECT * FROM posts'));
	}

	/** @return array{Database, Registry, Session} */
	private function fixture(?PDO $pdo = null): array
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('title', 'string');
		$registry = $definitions->build();
		$database = Database::fromPdo($pdo ?? new PDO('sqlite::memory:'));
		$database->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');

		return [$database, $registry, new Session($database, $registry)];
	}

	private function rowCount(Database $database): int
	{
		return (int) $database->fetchOne('SELECT COUNT(*) AS row_count FROM posts')['row_count'];
	}

	/** @param list<string> $events */
	private function recordFailureEvents(Session $session, array &$events): void
	{
		$session->on(OutcomeHook::Indeterminate, static function () use (&$events): void {
			$events[] = 'Indeterminate';
		});
		$session->on(OutcomeHook::RolledBack, static function () use (&$events): void {
			$events[] = 'RolledBack';
		});
		$session->on(FailureHook::Failed, static function (Throwable $cause, FlushStatus $status) use (&$events): void {
			$events[] = 'Failed ' . $status->getStage();
		});
		$session->on(FinishHook::Finished, static function (bool $committed) use (&$events): void {
			$events[] = $committed ? 'Finished committed' : 'Finished';
		});
	}

	private static function assertReplayBlocked(Session $session): void
	{
		try {
			$session->flush();
			self::fail('Expected flush replay to be blocked.');
		} catch (LogicException $failure) {
			self::assertStringContainsString('indeterminate', $failure->getMessage());
		}
	}
}

final class FlushTransactionPolicy extends AbstractPolicy
{
	public function before(OperationContext $context): ?bool
	{
		return ($context->data['title'] ?? null) !== 'denied';
	}
}

final class FlushTransactionPdo extends PDO
{
	public string $mode = '';
	public ?PDOException $commitFailure = null;
	public ?PDOException $rollbackFailure = null;

	public function beginTransaction(): bool
	{
		return $this->mode !== 'begin refused' && parent::beginTransaction();
	}

	public function commit(): bool
	{
		if ($this->mode === 'rollback failure') {
			throw $this->commitFailure = new PDOException('commit failed');
		}
		if ($this->mode === 'false before commit') {
			return false;
		}

		$confirmed = parent::commit();
		if ($this->mode === 'lost confirmation') {
			throw $this->commitFailure = new PDOException('Confirmação perdida');
		}

		return $this->mode !== 'false after commit' && $confirmed;
	}

	public function rollBack(): bool
	{
		if ($this->mode === 'rollback failure') {
			throw $this->rollbackFailure = new PDOException('cleanup failed');
		}

		return parent::rollBack();
	}

	public function rollbackForFixture(): bool
	{
		return parent::rollBack();
	}
}
