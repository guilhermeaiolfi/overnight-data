<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorSet;
use ON\Data\Behavior\On;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Hook\HookScope;
use ON\Data\Operation\Action;
use ON\Data\Operation\Middleware;
use ON\Data\Operation\OperationContext;
use ON\Data\Operation\OperationHook;
use ON\Data\Operation\Scoping;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\Enrichment;
use ON\Data\ORM\Hook\FailureHook;
use ON\Data\ORM\Hook\FinishHook;
use ON\Data\ORM\Hook\FlushHook;
use ON\Data\ORM\Hook\FlushStatus;
use ON\Data\ORM\Planning\Command;
use ON\Data\Query\Scope\Scope;
use ON\Data\Support\SimpleContainer;
use ON\Database\Database;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use UnitEnum;

final class BehaviorHooksTest extends TestCase
{
	public function testFilteredDeclarationOverridesDefinitionDefaultsOnSelectedCollections(): void
	{
		$definitions = new Definitions();
		$definitions->use(SoftDeletes::class);
		$definitions->use(SoftDeletes::class, ['field' => 'removed_at'], only: ['posts']);
		$definitions->collection('posts');
		$definitions->collection('comments');
		$registry = $definitions->build();
		self::assertTrue($registry->getCollection('posts')->hasField('removed_at'));
		self::assertFalse($registry->getCollection('posts')->hasField('deleted_at'));
		self::assertTrue($registry->getCollection('comments')->hasField('deleted_at'));
	}

	public function testInvalidAttributeFailsBeforeTheServiceIsResolved(): void
	{
		$invalid = new class () extends Behavior {
			#[On(OperationHook::Handle)]
			public static function read(OperationContext $operation, Middleware $scope): mixed
			{
				return $scope->next();
			}
		};
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('public instance method');
		BehaviorSet::empty()->with($invalid::class);
	}

	public function testRegistrySubscriptionRunsOnceAcrossCollectionsAndOnEmptyFlushes(): void
	{
		$db = Database::sqliteMemory();
		$definitions = new Definitions();
		$definitions->use(FlushTrace::class);
		foreach (['notes', 'posts'] as $name) {
			$definitions->collection($name)->primaryKey('id')->field('id', 'int');
			$db->sql("CREATE TABLE {$name} (id INTEGER PRIMARY KEY)");
		}
		$registry = Registry::fromArray($definitions->build()->toArray());
		$trace = new FlushTrace();
		$runtime = DataRuntime::fromDatabase($db, container: new SimpleContainer([FlushTrace::class => $trace]));
		$session = $runtime->session($registry);
		self::assertTrue($session->flush());
		self::assertSame(['start', 'finish'], $trace->events);
		$trace->events = [];
		$session->create(['id' => 1], $registry->getCollection('notes'));
		$session->create(['id' => 2], $registry->getCollection('posts'));
		self::assertTrue($session->flush());
		self::assertSame(['start', 'notes', 'posts', 'finish'], $trace->events);
		$trace->events = [];
		self::assertTrue($runtime->session()->flush());
		self::assertSame([], $trace->events);
	}

	public function testRuntimeFlushRegistrationWorksBeforeRegistryBindingAndSurvivesFailure(): void
	{
		$trace = new FlushTrace();
		$trace->fail = true;
		$runtime = DataRuntime::fromDatabase(Database::sqliteMemory(), container: new SimpleContainer([FlushTrace::class => $trace]));
		$session = $runtime->session(behaviors: $runtime->getBehaviors()->forFlush(FlushTrace::class));

		try {
			$session->flush();
			self::fail('The first flush must fail.');
		} catch (RuntimeException $error) {
			self::assertSame('before', $error->getMessage());
		}
		self::assertSame(['start', 'before_flush', 'finish'], $trace->events);
		$trace->fail = false;
		self::assertTrue($session->flush());
		self::assertSame(['start', 'before_flush', 'finish', 'start', 'finish'], $trace->events);
	}

	public function testBeforeFlushCannotBeInstalledOnFirstCollectionParticipation(): void
	{
		$this->expectException(InvalidArgumentException::class);
		BehaviorSet::empty()->forCollection('notes', FlushTrace::class);
	}

	public function testCollectionOptionsSurviveContinuationsAndReadHooksShareOnlyTheirOwnMetadata(): void
	{
		$db = Database::sqliteMemory();
		$definitions = new Definitions();
		foreach (['notes', 'posts'] as $name) {
			$db->sql("CREATE TABLE {$name} (id INTEGER PRIMARY KEY, label TEXT)");
			$collection = $definitions->collection($name)->primaryKey('id')->use(Labels::class, ['label' => $name]);
			$collection->field('id', 'int');
			$collection->field('label', 'string');
		}
		$registry = $definitions->build();
		$service = new Labels();
		$container = new SimpleContainer([Labels::class => $service]);
		$runtime = DataRuntime::fromDatabase($db, container: $container);
		$session = $runtime->session($registry);
		$notes = $registry->getCollection('notes');
		$posts = $registry->getCollection('posts');
		$session->create(['id' => 1], $notes);
		$session->create(['id' => 2], $posts);
		$session->create(['id' => 3], $notes);
		self::assertTrue($session->flush());
		self::assertSame(['notes', 'notes'], array_column($db->fetchAll('SELECT label FROM notes'), 'label'));
		self::assertSame(['posts'], array_column($db->fetchAll('SELECT label FROM posts'), 'label'));
		self::assertCount(2, $runtime->query($notes, permission: LabelPermission::Browse)->fetchAll());
		self::assertCount(2, $session->query($notes)->fetchAll());
		self::assertSame(['notes', 'notes'], $service->reads);
		$this->expectException(LogicException::class);
		$service->lastScope->getOptions();
	}

	public function testAWriteOnlySubscriberIsResolvedOncePerParticipatingCollection(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY)');
		$definitions = new Definitions();
		$definitions->collection('items')->primaryKey('id')->field('id', 'int');
		$definitions->collection('unused');
		$registry = $definitions->build();
		$lookups = 0;
		$probe = new class () extends Behavior {
			public int $calls = 0;

			#[On(CommandHook::Enrich)]
			#[On(CommandHook::BeforeExecute)]
			public function count(Command $command, HookScope $scope): void
			{
				$this->calls++;
			}
		};
		$container = new SimpleContainer([$probe::class => static function () use ($probe, &$lookups): Behavior {
			$lookups++;

			return $probe;
		}]);
		$runtime = DataRuntime::fromDatabase($db, container: $container, behaviors: BehaviorSet::empty()->with($probe::class));
		$session = $runtime->session($registry);
		$items = $registry->getCollection('items');
		self::assertSame([], $session->query($items)->fetchAll());
		self::assertSame(0, $lookups);
		foreach (range(1, 20) as $id) {
			$session->create(['id' => $id], $items);
		}
		self::assertTrue($session->flush());
		self::assertSame(1, $lookups);
		self::assertSame(40, $probe->calls);
	}
}

final class FlushTrace extends Behavior
{
	public array $events = [];
	public bool $fail = false;

	#[On(FlushHook::Before)]
	public function start(DateTimeImmutable $now, HookScope $scope): void
	{
		TestCase::assertNull($scope->getMetadata('started'));
		$scope->metadata('started', true);
		$this->events[] = 'start';
		if ($this->fail) {
			throw new RuntimeException('before');
		}
	}

	#[On(CommandHook::Enrich)]
	public function command(Command $command, Enrichment $scope): void
	{
		$this->events[] = $command->getCollection()->getName();
	}

	#[On(FailureHook::Failed)]
	public function failure(Throwable $error, FlushStatus $scope): void
	{
		$this->events[] = $scope->getStage();
	}

	#[On(FinishHook::Finished)]
	public function finish(bool $committed, FlushStatus $scope): void
	{
		TestCase::assertTrue($scope->getMetadata('started'));
		$this->events[] = 'finish';
	}
}

enum LabelPermission
{
	case Browse;
}

final class Labels extends Behavior
{
	public array $reads = [];
	public HookScope $lastScope;

	#[On(OperationHook::Permission)]
	public function map(UnitEnum $permission, HookScope $scope): ?Action
	{
		$scope->metadata('permission', $permission);

		return $permission === LabelPermission::Browse ? Action::List : null;
	}

	#[On(OperationHook::Handle)]
	public function read(OperationContext $operation, Middleware $scope): mixed
	{
		TestCase::assertNull($scope->getMetadata('read'));
		TestCase::assertSame($operation->permission, $scope->getMetadata('permission', Action::List));
		$scope->metadata('read', $scope->getOptions()['label']);
		$this->lastScope = $scope;

		return $scope->next();
	}

	#[On(OperationHook::Scope)]
	public function filter(CollectionInterface $collection, Scoping $scope): ?Scope
	{
		if ($scope->getOperation()?->operation === Action::List) {
			$this->reads[] = $scope->getMetadata('read');
		}

		return null;
	}

	#[On(CommandHook::Enrich)]
	public function write(Command $command, Enrichment $scope): Closure
	{
		return static function (Command $command, Enrichment $scope): void {
			$command->values->set('label', $scope->getOptions()['label']);
		};
	}
}
