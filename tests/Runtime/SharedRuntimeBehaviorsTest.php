<?php

declare(strict_types=1);

namespace Tests\ON\Data\Runtime;

use Closure;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Operation\WriteValidatorInterface;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Session;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use function ON\Data\Query\x;
use ON\Data\Support\SimpleServiceResolver;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pdo_sqlite')]
final class SharedRuntimeBehaviorsTest extends TestCase
{
	private PDO $pdo;
	private Registry $registry;
	private CollectionInterface $articles;

	protected function setUp(): void
	{
		$this->pdo = new PDO('sqlite::memory:');
		$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$this->pdo->exec('CREATE TABLE articles (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, visible INTEGER NOT NULL DEFAULT 1)');

		// Plain registry with NO compiled collection or registry behaviors.
		$definitions = new Definitions();
		$definitions->collection('articles')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->field('visible', 'int')->default(1)->end();

		$this->registry = $definitions->build();
		$articles = $this->registry->getCollection('articles');
		self::assertNotNull($articles);
		$this->articles = $articles;
	}

	public function testLateRuntimeRegistrationAppliesToReadsAndWritesAcrossDerivedRuntimesOnPlainRegistry(): void
	{
		$log = new SharedRuntimeBehaviorLog();
		$services = new SimpleServiceResolver([
			SharedRuntimeRegistryAddon::class => new SharedRuntimeRegistryAddon($log),
			SharedRuntimeVisibleAddon::class => new SharedRuntimeVisibleAddon($log),
		]);

		$behaviors = new BehaviorResolver($services);
		$validator = new class () implements WriteValidatorInterface {
			public int $calls = 0;

			public function validateDraft(FlushDraft $draft): void
			{
			}

			public function validateFlushResult(FlushResult $result): void
			{
				$this->calls++;
			}
		};

		$base = (new SqlRuntimeFactory())->create($this->pdo)
			->withServices($services)
			->withBehaviors($behaviors);

		// Warm up a prior read and write on the plain registry BEFORE any runtime handler is registered,
		// so compiled-metadata lookup has already observed no behaviors.
		$session = $base->session();
		$session->create(['title' => 'Seed Visible', 'visible' => 1], $this->articles);
		$session->create(['title' => 'Seed Hidden', 'visible' => 0], $this->articles);
		$session->flush();
		self::assertSame(2, $base->query($this->articles)->count());
		self::assertSame([], $log->events);

		// Create derived runtimes BEFORE registering the runtime-only handlers.
		$request = $base->forUser((object) ['id' => 7]);
		$trusted = $request->withoutAuthorization();
		$validated = $base->withValidator($validator);
		$reboundServices = new SimpleServiceResolver([
			SharedRuntimeRegistryAddon::class => new SharedRuntimeRegistryAddon($log, 'rebound'),
			SharedRuntimeVisibleAddon::class => new SharedRuntimeVisibleAddon($log),
		]);
		$rebound = $base->withServices($reboundServices);

		// Now register runtime-only registry and collection behaviors through the shared BehaviorResolver.
		$behaviors->registerForRegistry(SharedRuntimeRegistryAddon::class, ['tag' => 'rev']);
		$behaviors->registerForCollection('articles', SharedRuntimeVisibleAddon::class);

		// Reads on base and every previously-derived runtime now run both runtime-only handlers!
		self::assertSame(1, $base->query($this->articles)->count());
		self::assertSame([['title' => 'Seed Visible']], $this->titles($request));
		self::assertSame([['title' => 'Seed Visible']], $this->titles($trusted));
		self::assertSame([['title' => 'Seed Visible']], $this->titles($validated));
		self::assertSame([['title' => 'Seed Visible']], $this->titles($rebound));
		self::assertContains('registry:default:handle:List', $log->events);
		self::assertContains('registry:rebound:handle:List', $log->events);

		// Writes on derived runtimes run handle, transform, beforeCommit, afterCommit, and afterFlushCommit!
		$log->events = [];
		$writeSession = $validated->session();
		$writeSession->create(['title' => 'New Article'], $this->articles);
		$writeSession->flush();

		self::assertSame(1, $validator->calls);
		self::assertSame([
			'registry:default:handle:Create',
			'visible:handle:Create',
			'registry:default:transform:articles',
			'visible:transform:articles',
			'registry:default:beforeCommit:articles',
			'visible:beforeCommit:articles',
			'registry:default:afterCommit:articles',
			'visible:afterCommit:articles',
			'registry:default:afterFlushCommit',
		], $log->events);

		// Registering via $base->getBehaviors() shares the same underlying registrations too.
		$log->events = [];
		$base->getBehaviors()->registerForRegistry(SharedLateRegistryAddon::class);
		$services->instance(SharedLateRegistryAddon::class, new SharedLateRegistryAddon($log));

		$request->query($this->articles)->count();
		self::assertContains('late:handle:List', $log->events);
	}

	public function testTrustedDisablingDoesNotLeakAndForUserReenablesAllRuntimeHandlers(): void
	{
		$log = new SharedRuntimeBehaviorLog();
		$services = new SimpleServiceResolver([
			SharedRuntimeRegistryAddon::class => new SharedRuntimeRegistryAddon($log),
			SharedRuntimeVisibleAddon::class => new SharedRuntimeVisibleAddon($log),
			SharedLateRegistryAddon::class => new SharedLateRegistryAddon($log),
		]);

		$behaviors = new BehaviorResolver($services);
		$behaviors->registerForRegistry(SharedRuntimeRegistryAddon::class);
		$behaviors->registerForCollection('articles', SharedRuntimeVisibleAddon::class);

		$base = (new SqlRuntimeFactory())->create($this->pdo)
			->withServices($services)
			->withBehaviors($behaviors);

		$seed = $base->withoutBehaviors()->session();
		$seed->create(['title' => 'Visible', 'visible' => 1], $this->articles);
		$seed->create(['title' => 'Hidden', 'visible' => 0], $this->articles);
		$seed->flush();

		$withoutVisible = $base->withoutBehaviors(SharedRuntimeVisibleAddon::class);
		$withoutAll = $base->withoutBehaviors();

		// Registering a new runtime behavior after withoutBehaviors() stays disabled on $withoutAll
		// but activates on $base and $withoutVisible.
		$behaviors->registerForRegistry(SharedLateRegistryAddon::class);

		// 1. $withoutAll disables everything (including late registrations).
		$log->events = [];
		self::assertSame(2, $withoutAll->query($this->articles)->count());
		self::assertSame([], $log->events);

		// 2. $withoutVisible disables only SharedRuntimeVisibleAddon; registry addons still run.
		$log->events = [];
		self::assertSame(2, $withoutVisible->query($this->articles)->count());
		self::assertContains('registry:default:handle:List', $log->events);
		self::assertContains('late:handle:List', $log->events);
		self::assertNotContains('visible:handle:List', $log->events);

		// 3. $base is unaffected by derived disabling.
		$log->events = [];
		self::assertSame(1, $base->query($this->articles)->count());
		self::assertContains('registry:default:handle:List', $log->events);
		self::assertContains('visible:handle:List', $log->events);
		self::assertContains('late:handle:List', $log->events);

		// 4. forUser() on a disabled runtime re-enables all runtime handlers.
		$log->events = [];
		$reenabled = $withoutAll->forUser((object) ['id' => 1]);
		self::assertSame(1, $reenabled->query($this->articles)->count());
		self::assertContains('registry:default:handle:List', $log->events);
		self::assertContains('visible:handle:List', $log->events);
		self::assertContains('late:handle:List', $log->events);

		// 5. Passing $withoutAll->getBehaviors() to a fresh runtime shares registrations without leaking disabled state!
		$log->events = [];
		$fresh = (new SqlRuntimeFactory())->create($this->pdo)
			->withServices($services)
			->withBehaviors($withoutAll->getBehaviors());
		self::assertSame(1, $fresh->query($this->articles)->count());
		self::assertContains('registry:default:handle:List', $log->events);
		self::assertContains('visible:handle:List', $log->events);
		self::assertContains('late:handle:List', $log->events);
	}

	public function testSharedRuntimeBehaviorsIsolateTransientOperationStateAcrossDerivedRuntimesAndReentrancy(): void
	{
		$outerIds = [];
		$innerIds = [];
		$derivedRef = null;

		$services = new SimpleServiceResolver();
		$services->factory(
			SharedTransientRuntimeAddon::class,
			static function () use (&$derivedRef, &$outerIds, &$innerIds): SharedTransientRuntimeAddon {
				return new SharedTransientRuntimeAddon($derivedRef, $outerIds, $innerIds);
			},
		);

		$behaviors = new BehaviorResolver($services);
		$base = (new SqlRuntimeFactory())->create($this->pdo)
			->withServices($services)
			->withBehaviors($behaviors);
		$derivedRef = $base->forUser((object) ['id' => 1]);

		$behaviors->registerForRegistry(SharedTransientRuntimeAddon::class);

		$session = $base->session();
		$session->create(['title' => 'Outer Write'], $this->articles);
		$session->flush();

		// Outer flush saw one consistent instance across handle -> transform -> beforeCommit -> afterCommit -> afterFlushCommit -> handle-exit.
		self::assertCount(6, $outerIds);
		self::assertCount(1, array_unique($outerIds));

		// Re-entrant read on $derivedRef inside afterFlushCommit got a distinct transient instance.
		self::assertCount(1, $innerIds);
		self::assertNotSame($outerIds[0], $innerIds[0]);

		// A subsequent independent read on $derivedRef gets yet another fresh instance.
		$derivedRef->query($this->articles)->fetchAll();
		self::assertCount(2, $innerIds);
		self::assertNotSame($innerIds[0], $innerIds[1]);
	}

	public function testReplacingBehaviorResolverOnlyRetainsExplicitRuntimeServices(): void
	{
		$log = new SharedRuntimeBehaviorLog();
		$first = new SimpleServiceResolver([
			SharedRuntimeRegistryAddon::class => new SharedRuntimeRegistryAddon($log, 'first'),
		]);
		$second = new SimpleServiceResolver([
			SharedRuntimeRegistryAddon::class => new SharedRuntimeRegistryAddon($log, 'second'),
		]);
		$runtime = (new SqlRuntimeFactory())->create($this->pdo)->withBehaviors(new BehaviorResolver($first));
		$replacement = (new BehaviorResolver($second))->registerForRegistry(SharedRuntimeRegistryAddon::class);

		$runtime->withBehaviors($replacement)->query($this->articles)->count();
		$runtime->withServices($first)->withBehaviors($replacement)->query($this->articles)->count();

		self::assertSame(['registry:second:handle:List', 'registry:first:handle:List'], $log->events);
	}

	public function testServiceResolverAdoptionAndUnrelatedCollectionRegistrations(): void
	{
		$log = new SharedRuntimeBehaviorLog();
		$services = new SimpleServiceResolver([
			SharedRuntimeRegistryAddon::class => new SharedRuntimeRegistryAddon($log),
		]);

		// Supplying services via BehaviorResolver without a separate withServices() call still resolves dependencies.
		$behaviors = new BehaviorResolver($services);
		$behaviors->registerForRegistry(SharedRuntimeRegistryAddon::class);
		$runtime = (new SqlRuntimeFactory())->create($this->pdo)->withBehaviors($behaviors);
		$runtime->query($this->articles)->count();
		self::assertSame(['registry:default:handle:List'], $log->events);

		// A collection-specific runtime registration for an unrelated collection does not activate this registry.
		$otherBehaviors = new BehaviorResolver();
		$otherBehaviors->registerForCollection('other_collection', SharedRuntimeVisibleAddon::class);
		self::assertFalse($otherBehaviors->hasActiveRuntimeBehaviors($this->registry));
		$otherBehaviors->registerForCollection('articles', SharedRuntimeVisibleAddon::class);
		self::assertTrue($otherBehaviors->hasActiveRuntimeBehaviors($this->registry));
	}

	/** @return list<array<string, mixed>> */
	private function titles(DataRuntime $runtime): array
	{
		$query = $runtime->query($this->articles);
		$query->select($query->field('title'));

		/** @var list<array<string, mixed>> */
		return $query->fetchAll();
	}
}

final class SharedRuntimeBehaviorLog
{
	/** @var list<string> */
	public array $events = [];
}

final class SharedRuntimeRegistryAddon extends RegistryBehavior
{
	public function __construct(
		private readonly SharedRuntimeBehaviorLog $log,
		private readonly string $label = 'default',
	) {
	}

	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		$this->log->events[] = "registry:{$this->label}:handle:{$context->operation->name}";

		return $next();
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$this->log->events[] = "registry:{$this->label}:transform:{$draft->get($id)->collection->getName()}";
	}

	public function beforeCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
		$this->log->events[] = "registry:{$this->label}:beforeCommit:{$write->collection->getName()}";
	}

	public function afterCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
		$this->log->events[] = "registry:{$this->label}:afterCommit:{$write->collection->getName()}";
	}

	public function afterFlushCommit(FlushResult $result, OperationContext $context, array $options): void
	{
		$this->log->events[] = "registry:{$this->label}:afterFlushCommit";
	}
}

final class SharedRuntimeVisibleAddon extends Behavior
{
	public function __construct(private readonly SharedRuntimeBehaviorLog $log)
	{
	}

	public function scope(mixed $user, ScopeContext $scope, array $options): Scope
	{
		return new Scope('visible', static fn (FieldSourceInterface $row) => x()->eq($row->field('visible'), 1));
	}

	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		$this->log->events[] = "visible:handle:{$context->operation->name}";

		return $next();
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$this->log->events[] = "visible:transform:{$draft->get($id)->collection->getName()}";
	}

	public function beforeCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
		$this->log->events[] = "visible:beforeCommit:{$write->collection->getName()}";
	}

	public function afterCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
		$this->log->events[] = "visible:afterCommit:{$write->collection->getName()}";
	}
}

final class SharedLateRegistryAddon extends RegistryBehavior
{
	public function __construct(private readonly SharedRuntimeBehaviorLog $log)
	{
	}

	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		$this->log->events[] = "late:handle:{$context->operation->name}";

		return $next();
	}
}

final class SharedTransientRuntimeAddon extends RegistryBehavior
{
	/**
	 * @param list<int> $outerIds
	 * @param list<int> $innerIds
	 */
	public function __construct(
		private ?DataRuntime &$derivedRuntime,
		private array &$outerIds,
		private array &$innerIds,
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

	public function beforeFlush(Session $session, OperationContext $context, array $options): void
	{
		// Participates in flush without changing outer count check below.
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$this->outerIds[] = spl_object_id($this);
	}

	public function beforeCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
		$this->outerIds[] = spl_object_id($this);
	}

	public function afterCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
		$this->outerIds[] = spl_object_id($this);
	}

	public function afterFlushCommit(FlushResult $result, OperationContext $context, array $options): void
	{
		$this->outerIds[] = spl_object_id($this);
		$this->derivedRuntime?->query($context->collection)->fetchAll();
	}
}
