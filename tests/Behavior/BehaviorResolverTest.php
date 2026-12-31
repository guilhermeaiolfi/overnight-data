<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use DateTimeImmutable;
use Fiber;
use InvalidArgumentException;
use LogicException;
use ON\Data\Behavior\ActorId;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Behavior\BehaviorSet;
use ON\Data\Behavior\Clock;
use ON\Data\Behavior\On;
use ON\Data\Behavior\TenantResolverInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\UnbuiltDefinitionException;
use ON\Data\Hook\HookScope;
use ON\Data\Operation\Action;
use ON\Data\Operation\Middleware;
use ON\Data\Operation\OperationContext;
use ON\Data\Operation\OperationHook;
use ON\Data\Support\SimpleContainer;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use stdClass;
use UnitEnum;

final class BehaviorResolverTest extends TestCase
{
	public function testRunExecutesRegistryOuterAndCollectionInnerInRegistrationOrder(): void
	{
		$events = [];

		$regA = new class ($events) extends Behavior {
			/** @param list<string> $events */
			public function __construct(private array &$events)
			{
			}

			#[On(OperationHook::Handle)]
			public function handle(OperationContext $context, Middleware $scope): mixed
			{
				$this->events[] = 'regA:before';
				$result = $scope->next();
				$this->events[] = 'regA:after';

				return $result;
			}
		};

		$regB = new class ($events) extends Behavior {
			/** @param list<string> $events */
			public function __construct(private array &$events)
			{
			}

			#[On(OperationHook::Handle)]
			public function handle(OperationContext $context, Middleware $scope): mixed
			{
				$this->events[] = 'regB:before';
				$result = $scope->next();
				$this->events[] = 'regB:after';

				return $result;
			}
		};

		$colA = new class ($events) extends Behavior {
			/** @param list<string> $events */
			public function __construct(private array &$events)
			{
			}

			#[On(OperationHook::Handle)]
			public function handle(OperationContext $context, Middleware $scope): mixed
			{
				$this->events[] = 'colA:before';
				$result = $scope->next();
				$this->events[] = 'colA:after';

				return $result;
			}
		};

		$colB = new class ($events) extends Behavior {
			/** @param list<string> $events */
			public function __construct(private array &$events)
			{
			}

			#[On(OperationHook::Handle)]
			public function handle(OperationContext $context, Middleware $scope): mixed
			{
				$this->events[] = 'colB:before';
				$result = $scope->next();
				$this->events[] = 'colB:after';

				return $result;
			}
		};

		$container = (new SimpleContainer())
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

		$items = $definitions->build()->getCollection('items');
		self::assertNotNull($items);

		$resolver = new BehaviorResolver($container);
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

	public function testTransientFactoriesControlHandlerLifetimeEvenForNestedReads(): void
	{
		$created = 0;
		$container = (new SimpleContainer())->factory(ResolverTransientBehavior::class, static function () use (&$created): ResolverTransientBehavior {
			return new ResolverTransientBehavior(++$created);
		});
		$definitions = new Definitions();
		$definitions->collection('items')->use(ResolverTransientBehavior::class);
		$items = $definitions->build()->getCollection('items');
		$resolver = new BehaviorResolver($container);
		$operation = new OperationContext($items, Action::Get);
		$nested = new OperationContext($items, Action::Get);
		$fiber = new Fiber(static fn () => $resolver->run($operation, static fn () => Fiber::suspend()));
		$fiber->start();
		self::assertSame([2, 'nested'], $resolver->run($nested, static fn () => 'nested'));
		$fiber->resume('outer');
		self::assertSame([1, 'outer'], $fiber->getReturn());
		self::assertSame([3, 'again'], $resolver->run(new OperationContext($items, Action::Get), static fn () => 'again'));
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

			#[On(OperationHook::Handle)]
			public function handle(OperationContext $context, Middleware $scope): mixed
			{
				$this->events[] = 'rev:' . ($scope->getOptions()['table'] ?? '');

				return $scope->next();
			}
		};

		$runtimeRegistryBehavior = new class ($events) extends Behavior {
			/** @param list<string> $events */
			public function __construct(private array &$events)
			{
			}

			#[On(OperationHook::Handle)]
			public function handle(OperationContext $context, Middleware $scope): mixed
			{
				$this->events[] = 'runtimeReg:' . ($scope->getOptions()['tag'] ?? '');

				return $scope->next();
			}
		};

		$container = (new SimpleContainer())
			->instance($revisionLike::class, $revisionLike)
			->instance($runtimeRegistryBehavior::class, $runtimeRegistryBehavior);

		$set = BehaviorSet::empty()
			->forCollection($posts, $revisionLike::class, ['table' => 'revisions'])
			->with($runtimeRegistryBehavior::class, ['tag' => 'live']);
		$resolver = new BehaviorResolver($container, behaviors: $set);

		// Sealed registry metadata and export remain completely untouched.
		self::assertSame($beforeExport, $registry->toArray());
		self::assertFalse(BehaviorResolver::has($posts, $revisionLike::class));
		self::assertFalse(BehaviorResolver::hasOnRegistry($registry, $runtimeRegistryBehavior::class));

		// Instance checks see runtime-only registrations.
		self::assertTrue($resolver->hasForCollection($posts, $revisionLike::class));
		self::assertTrue($resolver->hasForCollection($posts, $runtimeRegistryBehavior::class));

		$resolver->run(new OperationContext($posts, Action::Create), static function () use (&$events): void {
			$events[] = 'write';
		});

		self::assertSame(['runtimeReg:live', 'rev:revisions', 'write'], $events);
	}

	public function testOperationForTranslatesCustomPermissionsAndDetectsConflicts(): void
	{
		$regBehavior = new class () extends Behavior {
			#[On(OperationHook::Permission)]
			public function action(UnitEnum $permission, HookScope $scope): ?Action
			{
				return $permission === ResolverTestPermission::ViewDrafts ? Action::List : null;
			}
		};

		$colConflict = new class () extends Behavior {
			#[On(OperationHook::Permission)]
			public function action(UnitEnum $permission, HookScope $scope): ?Action
			{
				return $permission === ResolverTestPermission::ViewDrafts ? Action::List : null;
			}
		};

		$container = (new SimpleContainer())
			->instance($regBehavior::class, $regBehavior)
			->instance($colConflict::class, $colConflict);

		$definitions = new Definitions();
		$definitions->use($regBehavior::class);
		$definitions->collection('articles')->primaryKey('id')->field('id', 'int')->end();
		$definitions->collection('conflicting')->use($colConflict::class)->primaryKey('id')->field('id', 'int')->end();

		$registry = $definitions->build();
		$articles = $registry->getCollection('articles');
		$conflicting = $registry->getCollection('conflicting');
		self::assertNotNull($articles);
		self::assertNotNull($conflicting);

		$resolver = new BehaviorResolver($container);

		self::assertNull($resolver->operationFor($articles, Action::List));
		self::assertSame(Action::List, $resolver->operationFor($articles, ResolverTestPermission::ViewDrafts));
		self::assertNull($resolver->operationFor($articles, ResolverTestPermission::Archive));

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage("Multiple behaviors claim 'ViewDrafts' on 'conflicting'.");
		$resolver->operationFor($conflicting, ResolverTestPermission::ViewDrafts);
	}

	public function testRejectsInvalidRuntimeRegistrationsAndUnbuiltCollections(): void
	{
		$resolver = BehaviorSet::empty();

		try {
			$resolver->forCollection('', ResolverTransientBehavior::class);
			self::fail('Expected empty collection name to fail.');
		} catch (InvalidArgumentException) {
		}

		try {
			$resolver->with(stdClass::class);
			self::fail('Expected a non-behavior class to fail.');
		} catch (InvalidArgumentException) {
		}

		$unbuilt = (new Definitions())->collection('posts');

		try {
			$resolver->forCollection($unbuilt, ResolverTransientBehavior::class);
			self::fail('Expected unbuilt collection in forCollection() to fail.');
		} catch (UnbuiltDefinitionException) {
		}

		// Custom container returning a wrong type is rejected by BehaviorResolver.
		$badServices = new class () implements ContainerInterface {
			public function has(string $id): bool
			{
				return true;
			}

			public function get(string $id): mixed
			{
				return 42;
			}
		};
		$defs = new Definitions();
		$defs->collection('posts')->primaryKey('id')->field('id', 'int')->end();
		$builtPosts = $defs->build()->getCollection('posts');
		self::assertNotNull($builtPosts);

		$badResolver = new BehaviorResolver($badServices, behaviors: BehaviorSet::empty()->forCollection($builtPosts, ResolverTransientBehavior::class));

		$this->expectException(InvalidArgumentException::class);
		$badResolver->run(new OperationContext($builtPosts, Action::Get), static fn () => null);
	}

	public function testSharedHandlerHasFreshMetadataAfterFailure(): void
	{
		$behavior = new ResolverTransientBehavior(1);
		$definitions = new Definitions();
		$definitions->collection('items')->use($behavior::class);
		$items = $definitions->build()->getCollection('items');
		$resolver = new BehaviorResolver(new SimpleContainer([$behavior::class => $behavior]));

		try {
			$resolver->run(new OperationContext($items, Action::Get), static fn () => throw new LogicException('boom'));
			self::fail('The error must propagate.');
		} catch (LogicException $e) {
			self::assertSame('boom', $e->getMessage());
		}
		self::assertSame([1, 'ok'], $resolver->run(new OperationContext($items, Action::Get), static fn () => 'ok'));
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

	#[On(OperationHook::Handle)]
	public function wrap(OperationContext $operation, Middleware $scope): mixed
	{
		TestCase::assertNull($scope->getMetadata('sequence'));
		$scope->metadata('sequence', $this->sequence);

		return [$scope->getMetadata('sequence'), $scope->next()];
	}
}
