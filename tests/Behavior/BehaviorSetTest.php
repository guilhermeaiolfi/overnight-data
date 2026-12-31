<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use InvalidArgumentException;
use LogicException;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorBundleInterface;
use ON\Data\Behavior\BehaviorSet;
use ON\Data\Behavior\BuiltinBehaviors;
use ON\Data\Behavior\DefaultBehaviors;
use ON\Data\Behavior\FieldGenerators;
use ON\Data\Behavior\FlushBehaviorInterface;
use ON\Data\Behavior\InverseRelations;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\Behavior\TenantResolverInterface;
use ON\Data\Behavior\TenantScoped;
use ON\Data\Behavior\Timestamps;
use ON\Data\Behavior\WriteBehaviorInterface;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\GenerationContext;
use ON\Data\Definition\Field\Generator\PhpFieldGeneratorInterface;
use ON\Data\Definition\Registry;
use ON\Data\Operation\Execution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\HooksInterface;
use ON\Data\ORM\Planning\Command;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Support\SimpleContainer;
use ON\Database\Database;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

#[RequiresPhpExtension('pdo_sqlite')]
final class BehaviorSetTest extends TestCase
{
	public function testOneDeclarationBuildsTheSchemaAndActivatesReadsAndWrites(): void
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->use(ChannelBehavior::class, ['field' => 'channel']);

		$container = $this->createMock(ContainerInterface::class);
		$lookups = [];
		$container->method('get')->willReturnCallback(static function (string $id) use (&$lookups): object {
			$lookups[] = $id;

			return match ($id) {
				ChannelBehavior::class => new ChannelBehavior('public'),
				FieldGenerators::class => new FieldGenerators(),
				InverseRelations::class => new InverseRelations(),
			};
		});
		$registry = Registry::fromArray($definitions->build()->toArray());
		$collection = $registry->getCollection('posts');
		self::assertTrue($collection->hasField('channel'));
		self::assertSame([], $lookups);

		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, channel TEXT NOT NULL)');
		$db->sql("INSERT INTO posts VALUES (1, 'private')");
		$session = DataRuntime::fromDatabase($db, container: $container)->session($registry);
		self::assertSame($container, $session->container);
		$session->create(['id' => 2], $collection);
		self::assertTrue($session->flush());
		self::assertContains(ChannelBehavior::class, $lookups);
		$lookups = [];
		self::assertSame(['channel' => 'public'], $db->fetchOne('SELECT channel FROM posts WHERE id = 2'));
		self::assertSame([2], array_column($session->query($collection)->fetchAll(), 'id'));
		self::assertContains(ChannelBehavior::class, $lookups);
	}

	public function testNestedBundlesReplaceInPlaceAndInstallOncePerSession(): void
	{
		$db = Database::sqliteMemory();
		$db->sql("CREATE TABLE items (id INTEGER PRIMARY KEY, label TEXT DEFAULT 'database')");
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('label', 'string')->generator(LabelGenerator::class);
		$registry = $definitions->build();
		$runtime = DataRuntime::fromDatabase($db);
		$package = new class () implements BehaviorBundleInterface {
			public function compose(BehaviorSet $behaviors): BehaviorSet
			{
				return $behaviors->with(new DefaultBehaviors())
					->with(AppendLabel::class)
					->replace(FieldGenerators::class, SetLabel::class, ['label' => 'package'])
					->with(AppendLabel::class);
			}
		};

		$custom = $runtime->withBehaviors($package);
		$sessions = [
			$runtime->session($registry, behaviors: $package),
			$runtime->session($registry),
			$custom->withoutBehaviors(AppendLabel::class)->session($registry),
			$custom->session($registry),
			$runtime->withBehaviors($runtime->getBehaviors()->without(FieldGenerators::class))->session($registry),
		];
		foreach ($sessions as $id => $session) {
			$session->create(['id' => $id + 1], $registry->getCollection('items'));
			self::assertTrue($session->flush());
		}

		self::assertSame(['package!', 'default', 'package', 'package!', 'database'], array_column($db->fetchAll('SELECT label FROM items ORDER BY id'), 'label'));
		$execution = new Execution(new SimpleContainer(), behaviors: $package);
		self::assertFalse($execution->appliesTo($registry));
	}

	public function testSchemaBundlesExpandOfflineAndTenantEnforcementSurvivesRuntimeComposition(): void
	{
		$definitions = new Definitions();
		$bundle = new class () implements BehaviorBundleInterface {
			public function compose(BehaviorSet $behaviors): BehaviorSet
			{
				return $behaviors->with(TenantScoped::class);
			}
		};
		$definitions->use($bundle, only: ['posts']);
		$definitions->collection('posts')->policy(AllowAllPolicy::class)->primaryKey('id')->field('id', 'int');
		$definitions->collection('others')->use(BehaviorSet::empty()->with(Timestamps::class))->primaryKey('id')->field('id', 'int');
		$registry = Registry::fromArray($definitions->build()->toArray());
		self::assertTrue($registry->getCollection('others')->hasField('created_at'));
		self::assertFalse($registry->getCollection('others')->hasField('tenant_id'));
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, tenant_id INTEGER)');
		$db->sql('INSERT INTO posts VALUES (1, 7), (2, 9)');
		$container = BuiltinBehaviors::container(tenants: new class () implements TenantResolverInterface {
			public function resolve(mixed $user): int
			{
				return 7;
			}
		});
		$runtime = DataRuntime::fromDatabase($db, container: $container)->forUser(null);
		$set = $runtime->getBehaviors()->without(TenantScoped::class);
		$session = $runtime->session($registry, behaviors: $set);
		$posts = $registry->getCollection('posts');
		self::assertSame([1], array_column($session->query($posts)->fetchAll(), 'id'));
		$session->create(['id' => 3], $posts);
		self::assertTrue($session->flush());
		self::assertSame(['tenant_id' => 7], $db->fetchOne('SELECT tenant_id FROM posts WHERE id = 3'));

		$this->expectException(LogicException::class);
		$runtime->session($registry, behaviors: $set->without(FieldGenerators::class));
	}

	public function testAuthorizedSessionCannotRedirectACompiledSoftDeleteScope(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, deleted_at TEXT, alternate TEXT)');
		$db->sql("INSERT INTO posts VALUES (1, NULL, '2026-01-01'), (2, '2026-01-01', NULL)");
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')->primaryKey('id')->policy(AllowAllPolicy::class)->use(SoftDeletes::class);
		$posts->field('id', 'int');
		$posts->field('alternate', 'datetime')->nullable(true);
		$registry = $definitions->build();
		$runtime = DataRuntime::fromDatabase($db, container: BuiltinBehaviors::container())->forUser(null);
		$set = $runtime->getBehaviors()->forCollection('posts', SoftDeletes::class, ['field' => 'alternate']);
		$session = $runtime->session($registry, behaviors: $set);
		$query = $session->query($registry->getCollection('posts'));
		self::assertSame([1], array_column($query->select($query->field('id'))->fetchAll(), 'id'));
	}

	public function testRegistrationWaitsForAnIdleConnectionAndCanBeRetried(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY)');
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int');
		$registry = $definitions->build();
		$handler = new class () implements FlushBehaviorInterface {
			public int $calls = 0;

			public function registerFlush(HooksInterface $hooks, array $options, mixed $user): void
			{
				if (++$this->calls === 1) {
					throw new RuntimeException('Registration failed');
				}
			}
		};
		$runtime = DataRuntime::fromDatabase(Database::fromPdo($pdo), container: new SimpleContainer([$handler::class => $handler]));
		$session = $runtime->session($registry, behaviors: $runtime->getBehaviors()->with($handler::class));
		$session->create(['id' => 1], $registry->getCollection('posts'));
		$pdo->beginTransaction();

		try {
			$session->flush();
			self::fail('An existing transaction must block hook registration.');
		} catch (LogicException $error) {
			self::assertStringContainsString('idle connection', $error->getMessage());
		} finally {
			$pdo->rollBack();
		}
		self::assertSame(0, $handler->calls);

		try {
			$session->flush();
			self::fail('Expected registration failure.');
		} catch (RuntimeException $error) {
			self::assertSame('Registration failed', $error->getMessage());
		}
		self::assertTrue($session->flush());
		self::assertSame(2, $handler->calls);
		self::assertSame(1, $pdo->query('SELECT id FROM posts')->fetchColumn());
	}

	public function testBundleCyclesAreRejectedDuringComposition(): void
	{
		$cycle = new class () implements BehaviorBundleInterface {
			public function compose(BehaviorSet $behaviors): BehaviorSet
			{
				return $behaviors->with(new self());
			}
		};
		$this->expectException(LogicException::class);
		BehaviorSet::from($cycle);
	}

	public function testReplacingAnAbsentRegistrationIsAnError(): void
	{
		$this->expectException(InvalidArgumentException::class);
		BehaviorSet::empty()->replace(FieldGenerators::class, SetLabel::class);
	}
}

final class LabelGenerator implements PhpFieldGeneratorInterface
{
	public function generate(GenerationContext $context): string
	{
		return 'default';
	}
}

final class SetLabel implements WriteBehaviorInterface
{
	public function register(HooksInterface $hooks, CollectionInterface $collection, array $options, mixed $user, DataRuntime $runtime): void
	{
		$hooks->on(CommandHook::Enrich, static function (Command $command) use ($options): void {
			$command->values->set('label', $options['label']);
		});
	}
}

final class AppendLabel implements WriteBehaviorInterface
{
	public function register(HooksInterface $hooks, CollectionInterface $collection, array $options, mixed $user, DataRuntime $runtime): void
	{
		$hooks->on(CommandHook::Enrich, static function (Command $command): void {
			$command->values->set('label', $command->values->get('label') . '!');
		});
	}
}

final class ChannelBehavior extends Behavior implements WriteBehaviorInterface
{
	public function __construct(private readonly string $channel)
	{
	}

	public static function define(Collection $collection, array $options): void
	{
		$collection->field($options['field'], 'string');
	}

	public function scope(mixed $user, ScopeContext $scope, array $options): Scope
	{
		return new Scope('channel', fn (FieldSourceInterface $row) => $row->field($options['field'])->eq($this->channel), required: true);
	}

	public function register(HooksInterface $hooks, CollectionInterface $collection, array $options, mixed $user, DataRuntime $runtime): void
	{
		$hooks->on(CommandHook::Enrich, function (Command $command) use ($options): void {
			$command->values->set($options['field'], $this->channel);
		});
	}
}
