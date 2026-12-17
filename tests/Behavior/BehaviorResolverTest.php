<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use Closure;
use DateTimeImmutable;
use Fiber;
use InvalidArgumentException;
use LogicException;
use ON\Data\Behavior\ActorId;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Behavior\Clock;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\Behavior\TenantResolverInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\UnbuiltDefinitionException;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Support\ServiceResolverInterface;
use ON\Data\Support\SimpleServiceResolver;
use PHPUnit\Framework\TestCase;
use stdClass;
use UnitEnum;

final class BehaviorResolverTest extends TestCase
{
	public function testRunExecutesRegistryOuterAndCollectionInnerInRegistrationOrder(): void
	{
		$events = [];

		$regA = new class ($events) extends RegistryBehavior {
			/** @param list<string> $events */
			public function __construct(private array &$events)
			{
			}

			public function handle(OperationContext $context, Closure $next, array $options): mixed
			{
				$this->events[] = 'regA:before';
				$result = $next();
				$this->events[] = 'regA:after';

				return $result;
			}
		};

		$regB = new class ($events) extends RegistryBehavior {
			/** @param list<string> $events */
			public function __construct(private array &$events)
			{
			}

			public function handle(OperationContext $context, Closure $next, array $options): mixed
			{
				$this->events[] = 'regB:before';
				$result = $next();
				$this->events[] = 'regB:after';

				return $result;
			}
		};

		$colA = new class ($events) extends Behavior {
			/** @param list<string> $events */
			public function __construct(private array &$events)
			{
			}

			public function handle(OperationContext $context, Closure $next, array $options): mixed
			{
				$this->events[] = 'colA:before';
				$result = $next();
				$this->events[] = 'colA:after';

				return $result;
			}
		};

		$colB = new class ($events) extends Behavior {
			/** @param list<string> $events */
			public function __construct(private array &$events)
			{
			}

			public function handle(OperationContext $context, Closure $next, array $options): mixed
			{
				$this->events[] = 'colB:before';
				$result = $next();
				$this->events[] = 'colB:after';

				return $result;
			}
		};

		$services = (new SimpleServiceResolver())
			->instance($regA::class, $regA)
			->instance($regB::class, $regB)
			->instance($colA::class, $colA)
			->instance($colB::class, $colB);

		$definitions = new Definitions();
		$definitions->use($regA::class)->use($regB::class);
		$definitions->collection('items')
			->use($colA::class)
			->use($colB::class)
			->primaryKey('id')
			->field('id', 'int')->end();

		$items = $definitions->build($services)->getCollection('items');
		self::assertNotNull($items);

		$resolver = new BehaviorResolver($services);
		$result = $resolver->run(new OperationContext($items, Action::Get), static function () use (&$events): string {
			$events[] = 'core';

			return 'ok';
		});

		self::assertSame('ok', $result);
		self::assertSame([
			'regA:before',
			'regB:before',
			'colA:before',
			'colB:before',
			'core',
			'colB:after',
			'colA:after',
			'regB:after',
			'regA:after',
		], $events);
	}

	public function testTransientFactoryHandlersAreStableWithinAnOperationAndIsolatedAcrossOperations(): void
	{
		$createdCol = 0;
		$createdReg = 0;

		$services = (new SimpleServiceResolver())
			->factory(ResolverTransientBehavior::class, static function () use (&$createdCol): ResolverTransientBehavior {
				$createdCol++;

				return new ResolverTransientBehavior($createdCol);
			})
			->factory(ResolverTransientRegistryBehavior::class, static function () use (&$createdReg): ResolverTransientRegistryBehavior {
				$createdReg++;

				return new ResolverTransientRegistryBehavior($createdReg);
			});

		$definitions = new Definitions();
		$definitions->use(ResolverTransientRegistryBehavior::class);
		$definitions->collection('items')
			->use(ResolverTransientBehavior::class)
			->primaryKey('id')
			->field('id', 'int')->end();

		$registry = $definitions->build($services);
		$items = $registry->getCollection('items');
		self::assertNotNull($items);

		// Reset counts after build() so assertions measure runtime operation isolation only.
		$createdCol = 0;
		$createdReg = 0;

		$resolver = new BehaviorResolver($services);

		$op1 = new OperationContext($items, Action::Update);
		$outer = $resolver->forCollection($items, $op1)[0][0];
		$outerRegistry = $resolver->forRegistry($registry, $op1)[0][0];
		$resolver->run($op1, static function () use ($resolver, $items, $outer, $outerRegistry, $registry): void {
			$nested = new OperationContext($items, Action::Get);
			$resolver->run($nested, static function () use ($resolver, $items, $outer, $outerRegistry, $registry, $nested): void {
				self::assertNotSame($outer, $resolver->forCollection($items, $nested)[0][0]);
				self::assertNotSame($outerRegistry, $resolver->forRegistry($registry, $nested)[0][0]);
			});
		});
		self::assertSame($outer, $resolver->forCollection($items, $op1)[0][0]);
		self::assertSame($outerRegistry, $resolver->forRegistry($registry, $op1)[0][0]);

		$op2 = new OperationContext($items, Action::Update);
		$op2Col = $resolver->run($op2, static fn () => $resolver->forCollection($items, $op2)[0][0]);
		self::assertNotSame($outer, $op2Col);
		self::assertSame(3, $createdCol);
		self::assertSame(3, $createdReg);
	}

	public function testSuspendedOperationDoesNotShareItsHandlersWithUnrelatedLookups(): void
	{
		$definitions = new Definitions();
		$definitions->collection('posts')->use(ResolverTransientBehavior::class);
		$services = (new SimpleServiceResolver())->factory(
			ResolverTransientBehavior::class,
			static fn () => new ResolverTransientBehavior(1),
		);
		$posts = $definitions->build($services)->getCollection('posts');
		self::assertNotNull($posts);
		$resolver = new BehaviorResolver($services);
		$operation = new OperationContext($posts, Action::Create);
		$fiber = new Fiber(static fn () => $resolver->run($operation, static fn () => Fiber::suspend()));
		$fiber->start();
		$inside = $resolver->forCollection($posts, $operation)[0][0];
		$outside = $resolver->forCollection($posts)[0][0];
		$fiber->resume();

		self::assertNotSame($inside, $outside);
		self::assertSame($inside, $resolver->forCollection($posts, $operation)[0][0]);
	}

	public function testRuntimeOnlyRegistrationsAttachWithoutMutatingSealedRegistry(): void
	{
		$definitions = new Definitions();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end();

		$registry = $definitions->build();
		$beforeExport = $registry->toArray();
		$posts = $registry->getCollection('posts');
		self::assertNotNull($posts);

		$events = [];
		$revisionLike = new class ($events) extends Behavior {
			/** @param list<string> $events */
			public function __construct(private array &$events)
			{
			}

			public function handle(OperationContext $context, Closure $next, array $options): mixed
			{
				$this->events[] = 'rev:' . ($options['table'] ?? '');

				return $next();
			}
		};

		$runtimeRegistryBehavior = new class ($events) extends RegistryBehavior {
			/** @param list<string> $events */
			public function __construct(private array &$events)
			{
			}

			public function handle(OperationContext $context, Closure $next, array $options): mixed
			{
				$this->events[] = 'runtimeReg:' . ($options['tag'] ?? '');

				return $next();
			}
		};

		$services = (new SimpleServiceResolver())
			->instance($revisionLike::class, $revisionLike)
			->instance($runtimeRegistryBehavior::class, $runtimeRegistryBehavior);

		$resolver = (new BehaviorResolver($services))
			->registerForCollection($posts, $revisionLike::class, ['table' => 'revisions'])
			->registerForRegistry($runtimeRegistryBehavior::class, ['tag' => 'live']);

		// Sealed registry metadata and export remain completely untouched.
		self::assertSame($beforeExport, $registry->toArray());
		self::assertFalse(BehaviorResolver::has($posts, $revisionLike::class));
		self::assertFalse(BehaviorResolver::hasOnRegistry($registry, $runtimeRegistryBehavior::class));

		// Instance checks see runtime-only registrations.
		self::assertTrue($resolver->hasForCollection($posts, $revisionLike::class));
		self::assertTrue($resolver->hasForRegistry($registry, $runtimeRegistryBehavior::class));

		$resolver->run(new OperationContext($posts, Action::Create), static function () use (&$events): void {
			$events[] = 'write';
		});

		self::assertSame(['runtimeReg:live', 'rev:revisions', 'write'], $events);
	}

	public function testOperationForTranslatesCustomPermissionsAndDetectsConflicts(): void
	{
		$regBehavior = new class () extends RegistryBehavior {
			public function operationFor(CollectionInterface $collection, UnitEnum $permission, array $options): ?Action
			{
				return $permission === ResolverTestPermission::ViewDrafts ? Action::List : null;
			}
		};

		$colConflict = new class () extends Behavior {
			public function operationFor(UnitEnum $permission, array $options): ?Action
			{
				return $permission === ResolverTestPermission::ViewDrafts ? Action::List : null;
			}
		};

		$services = (new SimpleServiceResolver())
			->instance($regBehavior::class, $regBehavior)
			->instance($colConflict::class, $colConflict);

		$definitions = new Definitions();
		$definitions->use($regBehavior::class);
		$definitions->collection('articles')->primaryKey('id')->field('id', 'int')->end();
		$definitions->collection('conflicting')->use($colConflict::class)->primaryKey('id')->field('id', 'int')->end();

		$registry = $definitions->build($services);
		$articles = $registry->getCollection('articles');
		$conflicting = $registry->getCollection('conflicting');
		self::assertNotNull($articles);
		self::assertNotNull($conflicting);

		$resolver = new BehaviorResolver($services);

		self::assertNull($resolver->operationFor($articles, Action::List));
		self::assertSame(Action::List, $resolver->operationFor($articles, ResolverTestPermission::ViewDrafts));
		self::assertNull($resolver->operationFor($articles, ResolverTestPermission::Archive));

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage("Multiple behaviors claim 'ViewDrafts' on 'conflicting'.");
		$resolver->operationFor($conflicting, ResolverTestPermission::ViewDrafts);
	}

	public function testRejectsInvalidRuntimeRegistrationsAndUnbuiltCollections(): void
	{
		$resolver = new BehaviorResolver();

		try {
			$resolver->registerForCollection('', ResolverTransientBehavior::class);
			self::fail('Expected empty collection name to fail.');
		} catch (InvalidArgumentException) {
		}

		try {
			$resolver->registerForCollection('posts', ResolverTransientRegistryBehavior::class);
			self::fail('Expected RegistryBehavior in registerForCollection() to fail.');
		} catch (InvalidArgumentException) {
		}

		try {
			$resolver->registerForRegistry(ResolverTransientBehavior::class);
			self::fail('Expected Behavior in registerForRegistry() to fail.');
		} catch (InvalidArgumentException) {
		}

		$unbuilt = (new Definitions())->collection('posts');

		try {
			$resolver->registerForCollection($unbuilt, ResolverTransientBehavior::class);
			self::fail('Expected unbuilt collection in registerForCollection() to fail.');
		} catch (UnbuiltDefinitionException) {
		}

		// Custom resolver returning a wrong type is rejected by BehaviorResolver.
		$badServices = new class () implements ServiceResolverInterface {
			public function resolve(string $id): object
			{
				return new stdClass();
			}
		};
		$defs = new Definitions();
		$defs->collection('posts')->primaryKey('id')->field('id', 'int')->end();
		$builtPosts = $defs->build()->getCollection('posts');
		self::assertNotNull($builtPosts);

		$badResolver = (new BehaviorResolver($badServices))
			->registerForCollection($builtPosts, ResolverTransientBehavior::class);

		$this->expectException(InvalidArgumentException::class);
		$badResolver->forCollection($builtPosts);
	}

	public function testFailedOperationKeepsItsOwnHandlerForRollback(): void
	{
		$created = 0;
		$services = (new SimpleServiceResolver())->factory(
			ResolverTransientBehavior::class,
			static function () use (&$created): ResolverTransientBehavior {
				$created++;

				return new ResolverTransientBehavior($created);
			},
		);

		$definitions = new Definitions();
		$definitions->collection('items')
			->use(ResolverTransientBehavior::class)
			->primaryKey('id')
			->field('id', 'int')->end();
		$items = $definitions->build($services)->getCollection('items');
		self::assertNotNull($items);

		$created = 0;
		$resolver = new BehaviorResolver($services);
		$failedOp = new OperationContext($items, Action::Update);
		$firstHandler = null;

		try {
			$resolver->run($failedOp, static function () use ($resolver, $items, $failedOp, &$firstHandler): never {
				$firstHandler = $resolver->forCollection($items, $failedOp)[0][0];

				throw new LogicException('boom');
			});
			self::fail('Expected exception to propagate out of BehaviorResolver::run().');
		} catch (LogicException) {
		}

		self::assertSame($firstHandler, $resolver->forCollection($items, $failedOp)[0][0]);
		$afterFailure = $resolver->forCollection($items)[0][0];
		self::assertNotNull($firstHandler);
		self::assertNotSame($firstHandler, $afterFailure);
		self::assertSame(2, $created);
	}

	public function testClockActorIdAndTenantResolverContracts(): void
	{
		$clock = new Clock();
		self::assertInstanceOf(DateTimeImmutable::class, $clock->now());

		$actorId = new ActorId();
		self::assertNull($actorId->resolve(null));
		self::assertSame(42, $actorId->resolve(42));
		self::assertSame('user-1', $actorId->resolve('user-1'));
		self::assertSame('abc', $actorId->resolve(new class () {
			public function getId(): string
			{
				return 'abc';
			}
		}));

		try {
			$actorId->resolve(new class () {
				/** @return array<int, int> */
				public function getId(): array
				{
					return [1];
				}
			});
			self::fail('Expected non-scalar getId() return to fail.');
		} catch (InvalidArgumentException) {
		}

		try {
			$actorId->resolve(new stdClass());
			self::fail('Expected unsupported identity type to fail.');
		} catch (InvalidArgumentException) {
		}

		$tenants = new class () implements TenantResolverInterface {
			public function resolve(mixed $user): int|string|null
			{
				return is_array($user) ? ($user['tenant'] ?? null) : null;
			}
		};
		self::assertSame('acme', $tenants->resolve(['tenant' => 'acme']));
		self::assertNull($tenants->resolve(null));
	}
}

enum ResolverTestPermission
{
	case ViewDrafts;
	case Archive;
}

final class ResolverTransientBehavior extends Behavior
{
	public function __construct(public readonly int $sequence)
	{
	}
}

final class ResolverTransientRegistryBehavior extends RegistryBehavior
{
	public function __construct(public readonly int $sequence)
	{
	}
}
