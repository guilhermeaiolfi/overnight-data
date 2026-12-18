<?php

declare(strict_types=1);

namespace Tests\ON\Data\Runtime;

use Closure;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Operation\WriteValidatorInterface;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushPlanTransformerInterface;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Session;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Support\SimpleServiceResolver;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;
use Throwable;

/**
 * Regression tests for Audit Finding (1): explicit root OperationContext must keep
 * transient-factory handler instances identical across handle, scope planning, beforeFlush,
 * transform, commit, AND rollback (including nested writes), without leaking across operations.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class BehaviorHandlerIdentityTest extends TestCase
{
	public function testTransientRegistryAndCollectionHandlersStayIdenticalAcrossNestedCommitAndIsolateAcrossOperations(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');
		$db->exec('CREATE TABLE comments (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, body TEXT NOT NULL)');

		$trace = new HandlerIdentityTrace();
		$services = new SimpleServiceResolver();
		// Transient factories: every unscoped resolve() returns a brand-new instance!
		$services->factory(TransientRegistryTracker::class, static fn (): TransientRegistryTracker => new TransientRegistryTracker($trace));
		$services->factory(TransientCollectionTracker::class, static fn (): TransientCollectionTracker => new TransientCollectionTracker($trace));

		$definitions = new Definitions();
		$definitions->use(TransientRegistryTracker::class);
		$definitions->use(TransientCollectionTracker::class, only: ['posts', 'comments']);
		$definitions->collection('posts')->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->hasMany('comments', 'comments')->innerKey('id')->outerKey('post_id')->end();
		$definitions->collection('comments')->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('post_id', 'int')->end()
			->field('body', 'string')->end();

		$registry = $definitions->build($services);
		$runtime = $db->database->withServices($services)->forUser(null);

		$session = $runtime->session();
		$session->create([
			'title' => 'First',
			'comments' => [['body' => 'Nested']],
		], $registry->getCollection('posts'));
		$session->flush();

		// Every phase of operation #1 (including nested child collection scope & transform & afterCommit!)
		// MUST observe the exact same handler instance ID for RegistryBehavior and Behavior respectively.
		$regEvents = $trace->eventsFor('registry');
		$colEvents = $trace->eventsFor('collection');

		self::assertSame([
			'handle',
			'scope:posts',
			'scope:comments',
			'operationScope:posts',
			'beforeFlush',
			'transform:posts',
			'transform:comments',
			'beforeCommit:posts',
			'beforeCommit:comments',
			'afterCommit:posts',
			'afterCommit:comments',
			'afterFlushCommit',
		], array_column($regEvents, 'phase'));
		self::assertCount(1, array_unique(array_column($regEvents, 'instanceId')));

		self::assertSame([
			'handle',
			'scope:posts',
			'scope:comments',
			'operationScope:posts',
			'beforeFlush',
			'transform:posts',
			'transform:comments',
			'beforeCommit:posts',
			'beforeCommit:comments',
			'afterCommit:posts',
			'afterCommit:comments',
			'afterFlushCommit',
		], array_column($colEvents, 'phase'));
		self::assertCount(1, array_unique(array_column($colEvents, 'instanceId')));

		$firstRegistryId = $regEvents[0]['instanceId'];
		$firstCollectionId = $colEvents[0]['instanceId'];

		// A second independent operation MUST get fresh handler instances (no leaked state).
		$trace->reset();
		$query = $runtime->query($registry->getCollection('posts'));
		$query->select($query->field('title'));
		$query->relation('comments')->select('body');
		$query->fetchAll();

		$regReadEvents = $trace->eventsFor('registry');
		$colReadEvents = $trace->eventsFor('collection');
		self::assertCount(1, array_unique(array_column($regReadEvents, 'instanceId')));
		self::assertCount(1, array_unique(array_column($colReadEvents, 'instanceId')));
		self::assertNotSame($firstRegistryId, $regReadEvents[0]['instanceId']);
		self::assertNotSame($firstCollectionId, $colReadEvents[0]['instanceId']);

		$trace->reset();
		$session->create(['title' => 'Second'], $registry->getCollection('posts'));
		$session->create(['title' => 'Third'], $registry->getCollection('posts'));
		$session->flush();
		foreach (['registry', 'collection'] as $kind) {
			$events = $trace->eventsFor($kind);
			$counts = array_count_values(array_column($events, 'phase'));
			self::assertCount(1, array_unique(array_column($events, 'instanceId')));
			self::assertSame(2, $counts['handle']);
			self::assertSame(1, $counts['beforeFlush']);
			self::assertSame(2, $counts['afterCommit:posts']);
			self::assertSame(1, $counts['afterFlushCommit']);
		}

		$trace->reset();
		$session->create(['title' => 'Suppressed'], $registry->getCollection('posts'));
		$result = $session->flush(transformer: new class () implements FlushPlanTransformerInterface {
			public function transform(FlushDraft $draft): void
			{
				foreach (array_keys($draft->getWrites()) as $id) {
					$draft->remove($id);
				}
			}
		});
		self::assertSame([], $result->getExecutedWrites());
		foreach (['registry', 'collection'] as $kind) {
			$counts = array_count_values(array_column($trace->eventsFor($kind), 'phase'));
			self::assertSame(1, $counts['beforeFlush']);
			self::assertArrayNotHasKey('afterCommit:posts', $counts);
			self::assertSame(1, $counts['afterFlushCommit']);
		}
	}

	public function testTransientHandlersStayIdenticalAcrossRollbackAndSeeInstanceStateFromHandle(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');

		$trace = new HandlerIdentityTrace();
		$services = new SimpleServiceResolver();
		$services->factory(TransientRegistryTracker::class, static fn (): TransientRegistryTracker => new TransientRegistryTracker($trace));
		$services->factory(TransientCollectionTracker::class, static fn (): TransientCollectionTracker => new TransientCollectionTracker($trace));

		$definitions = new Definitions();
		$definitions->use(TransientRegistryTracker::class);
		$definitions->collection('posts')->policy(AllowAllPolicy::class)
			->use(TransientCollectionTracker::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();

		$registry = $definitions->build($services);
		$failingValidator = new class () implements WriteValidatorInterface {
			public function validateDraft(FlushDraft $draft): void
			{
			}

			public function validateFlushResult(FlushResult $result): void
			{
				throw new RuntimeException('boom in beforeCommit');
			}
		};
		$runtime = $db->database->withServices($services)->withValidator($failingValidator)->forUser(null);

		try {
			$session = $runtime->session();
			$session->create(['title' => 'Will Fail'], $registry->getCollection('posts'));
			$session->flush();
			self::fail('Expected beforeCommit failure.');
		} catch (RuntimeException $error) {
			self::assertSame('boom in beforeCommit', $error->getMessage());
		}

		$regEvents = $trace->eventsFor('registry');
		$colEvents = $trace->eventsFor('collection');

		self::assertSame('afterFlushRollback', $regEvents[array_key_last($regEvents)]['phase']);
		self::assertSame('afterFlushRollback', $colEvents[array_key_last($colEvents)]['phase']);
		self::assertCount(1, array_unique(array_column($regEvents, 'instanceId')));
		self::assertCount(1, array_unique(array_column($colEvents, 'instanceId')));
		// Rollback saw the per-operation token written during handle() on the exact same instance!
		self::assertTrue($regEvents[array_key_last($regEvents)]['sawHandleToken']);
		self::assertTrue($colEvents[array_key_last($colEvents)]['sawHandleToken']);
	}

	public function testReentrantInnerOperationUsesIndependentTransientInstancesWithoutDisturbingOuterOperation(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');

		$trace = new HandlerIdentityTrace();
		$innerIds = [];
		$outerHandleIds = [];
		$runtimeRef = null;

		$services = new SimpleServiceResolver();
		$services->factory(ReentrantTransientBehavior::class, static function () use (&$runtimeRef, &$innerIds, &$outerHandleIds): ReentrantTransientBehavior {
			return new ReentrantTransientBehavior($runtimeRef, $innerIds, $outerHandleIds);
		});

		$definitions = new Definitions();
		$definitions->collection('posts')->policy(AllowAllPolicy::class)
			->use(ReentrantTransientBehavior::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();

		$registry = $definitions->build($services);
		$runtimeRef = $db->database->withServices($services)->forUser(null);

		$session = $runtimeRef->session();
		$session->create(['title' => 'Outer'], $registry->getCollection('posts'));
		$session->flush();

		// Outer handle -> transform -> afterCommit -> handle-exit all saw the SAME outer instance,
		// while the re-entrant inner list() inside afterFlushCommit got a DIFFERENT instance!
		self::assertCount(4, $outerHandleIds);
		self::assertCount(1, array_unique($outerHandleIds));
		self::assertCount(1, $innerIds);
		self::assertNotSame($outerHandleIds[0], $innerIds[0]);
	}
}

final class HandlerIdentityTrace
{
	/** @var list<array{kind: string, phase: string, instanceId: int, sawHandleToken: bool}> */
	public array $events = [];

	public function record(string $kind, string $phase, object $instance, bool $sawHandleToken = false): void
	{
		$this->events[] = [
			'kind' => $kind,
			'phase' => $phase,
			'instanceId' => spl_object_id($instance),
			'sawHandleToken' => $sawHandleToken,
		];
	}

	/**
	 * @return list<array{kind: string, phase: string, instanceId: int, sawHandleToken: bool}>
	 */
	public function eventsFor(string $kind): array
	{
		return array_values(array_filter(
			$this->events,
			static fn (array $event): bool => $event['kind'] === $kind,
		));
	}

	public function reset(): void
	{
		$this->events = [];
	}
}

final class TransientRegistryTracker extends RegistryBehavior
{
	private bool $handleStarted = false;

	public function __construct(private readonly HandlerIdentityTrace $trace)
	{
	}

	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		$this->handleStarted = true;
		$this->trace->record('registry', 'handle', $this, true);

		return $next();
	}

	public function scope(CollectionInterface $collection, mixed $user, ScopeContext $scope, array $options): ?Scope
	{
		$this->trace->record('registry', 'scope:' . $collection->getName(), $this, $this->handleStarted);

		return null;
	}

	public function operationScope(OperationContext $context, ScopeContext $scope, array $options): ?Scope
	{
		$this->trace->record('registry', 'operationScope:' . $context->collection->getName(), $this, $this->handleStarted);

		return null;
	}

	public function beforeFlush(Session $session, OperationContext $context, array $options): void
	{
		$this->trace->record('registry', 'beforeFlush', $this, $this->handleStarted);
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$this->trace->record('registry', 'transform:' . $draft->get($id)->collection->getName(), $this, $this->handleStarted);
	}

	public function beforeCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
		$this->trace->record('registry', 'beforeCommit:' . $write->collection->getName(), $this, $this->handleStarted);
	}

	public function afterCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
		$this->trace->record('registry', 'afterCommit:' . $write->collection->getName(), $this, $this->handleStarted);
	}

	public function afterFlushCommit(FlushResult $result, OperationContext $context, array $options): void
	{
		$this->trace->record('registry', 'afterFlushCommit', $this, $this->handleStarted);
	}

	public function afterFlushRollback(Throwable $exception, OperationContext $context, array $options): void
	{
		$this->trace->record('registry', 'afterFlushRollback', $this, $this->handleStarted);
	}
}

final class TransientCollectionTracker extends Behavior
{
	private bool $handleStarted = false;

	public function __construct(private readonly HandlerIdentityTrace $trace)
	{
	}

	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		$this->handleStarted = true;
		$this->trace->record('collection', 'handle', $this, true);

		return $next();
	}

	public function scope(mixed $user, ScopeContext $scope, array $options): ?Scope
	{
		// Record which collection is being scoped via the stack isn't passed here; record order from calls.
		$existing = array_filter($this->trace->eventsFor('collection'), static fn (array $e): bool => str_starts_with($e['phase'], 'scope:'));
		$label = count($existing) === 0 ? 'scope:posts' : 'scope:comments';
		$this->trace->record('collection', $label, $this, $this->handleStarted);

		return null;
	}

	public function operationScope(OperationContext $context, ScopeContext $scope, array $options): ?Scope
	{
		$this->trace->record('collection', 'operationScope:' . $context->collection->getName(), $this, $this->handleStarted);

		return null;
	}

	public function beforeFlush(Session $session, OperationContext $context, array $options): void
	{
		$this->trace->record('collection', 'beforeFlush', $this, $this->handleStarted);
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$this->trace->record('collection', 'transform:' . $draft->get($id)->collection->getName(), $this, $this->handleStarted);
	}

	public function beforeCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
		$this->trace->record('collection', 'beforeCommit:' . $write->collection->getName(), $this, $this->handleStarted);
	}

	public function afterCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
		$this->trace->record('collection', 'afterCommit:' . $write->collection->getName(), $this, $this->handleStarted);
	}

	public function afterFlushCommit(FlushResult $result, OperationContext $context, array $registrations): void
	{
		$this->trace->record('collection', 'afterFlushCommit', $this, $this->handleStarted);
	}

	public function afterFlushRollback(Throwable $exception, OperationContext $context, array $registrations): void
	{
		$this->trace->record('collection', 'afterFlushRollback', $this, $this->handleStarted);
	}
}

final class ReentrantTransientBehavior extends Behavior
{
	/**
	 * @param list<int> $innerIds
	 * @param list<int> $outerIds
	 */
	public function __construct(
		private ?DataRuntime &$runtime,
		private array &$innerIds,
		private array &$outerIds,
	) {
	}

	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		if ($context->operation === Action::List) {
			$this->innerIds[] = spl_object_id($this);

			return $next();
		}

		$this->outerIds[] = spl_object_id($this);
		$result = $next();
		$this->outerIds[] = spl_object_id($this);

		return $result;
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$this->outerIds[] = spl_object_id($this);
	}

	public function afterFlushCommit(FlushResult $result, OperationContext $context, array $registrations): void
	{
		$this->outerIds[] = spl_object_id($this);
		$this->runtime?->query($context->collection)->fetchAll();
	}
}
