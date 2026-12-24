<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use DateTimeImmutable;
use LogicException;
use ON\Data\Behavior\ActorId;
use ON\Data\Behavior\Auditable;
use ON\Data\Behavior\Blameable;
use ON\Data\Behavior\BuiltinBehaviors;
use ON\Data\Behavior\Clock;
use ON\Data\Behavior\Slug;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\Behavior\TenantResolverInterface;
use ON\Data\Behavior\TenantScoped;
use ON\Data\Behavior\Timestamps;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\DataRuntime;
use ON\Data\DataRuntimeProvider;
use ON\Data\Definition\Definitions;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Support\SimpleServiceResolver;
use ON\Database\Database;
use PDO;
use PHPUnit\Framework\TestCase;

final class BuiltinBehaviorsServiceWiringTest extends TestCase
{
	public function testOfflineDefinitionsBuildRequiresNoDatabaseOrTenantResolver(): void
	{
		$definitions = $this->createAllBehaviorsDefinitions();
		$registry = $definitions->build(BuiltinBehaviors::resolver());

		self::assertTrue($registry->hasCollection('audit_logs'));
		self::assertTrue($registry->getCollection('posts')?->hasField('tenant_id'));
		self::assertTrue($registry->getCollection('posts')?->hasField('deleted_at'));
		self::assertTrue($registry->getCollection('posts')?->hasField('created_at'));
		self::assertTrue($registry->getCollection('posts')?->hasField('updated_at'));
		self::assertTrue($registry->getCollection('posts')?->hasField('created_by'));
		self::assertTrue($registry->getCollection('posts')?->hasField('updated_by'));
		self::assertTrue($registry->getCollection('posts')?->hasField('slug'));
	}

	public function testLazyDataRuntimeProviderStaysOfflineDuringBuildAndMemoizesAtRuntime(): void
	{
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite driver is required.');
		}

		$runtimeCalls = 0;
		$pdo = $this->createSqlitePdo();
		$services = BuiltinBehaviors::resolver(
			runtime: static function () use (&$runtimeCalls, $pdo): DataRuntime {
				$runtimeCalls++;

				return (new SqlRuntimeFactory())->create($pdo);
			},
			tenants: new class () implements TenantResolverInterface {
				public function resolve(mixed $user): int|string|null
				{
					return $user instanceof WiringActorUser ? $user->tenant : null;
				}
			},
		);

		$registry = $this->createAllBehaviorsDefinitions()->build($services);
		self::assertSame(0, $runtimeCalls, 'Definitions::build() must not invoke the lazy DataRuntimeProvider.');

		$posts = $registry->getCollection('posts');
		self::assertNotNull($posts);
		$user = new WiringActorUser('usr-1', 1);
		$request = (new SqlRuntimeFactory())->create($pdo)->withServices($services)->forUser($user);
		$session = $request->session($registry);
		$session->create(['title' => 'Lazy Runtime'], $posts);
		$session->flush();

		self::assertSame(0, $runtimeCalls);
		$provider = $services->resolve(DataRuntimeProvider::class);
		self::assertSame($provider->get(), $provider->get());
		self::assertSame(1, $runtimeCalls, 'DataRuntimeProvider must memoize the resolved DataRuntime.');
		$query = $request->query($posts);
		$row = $query->select($query->field('slug'))->fetchOne(1);
		self::assertSame('lazy-runtime', $row['slug']);
	}

	public function testV2LateBindingOfTenantResolverAfterOfflineBuildWithoutRuntimeProvider(): void
	{
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite driver is required.');
		}

		$services = BuiltinBehaviors::resolver();
		$registry = $this->createAllBehaviorsDefinitions()->build($services);

		$pdo = $this->createSqlitePdo();
		$runtime = DataRuntime::fromDatabase(Database::fromPdo($pdo), services: $services);
		$posts = $registry->getCollection('posts');
		self::assertNotNull($posts);
		$user = new WiringActorUser('usr-42', 1);
		$request = $runtime->forUser($user);

		// Before binding TenantResolverInterface, running TenantScoped fails clearly.
		try {
			$query = $request->query($posts);
			$query->select($query->field('id'))->fetchAll();
			self::fail('Expected missing TenantResolverInterface to fail at runtime.');
		} catch (LogicException $error) {
			self::assertStringContainsString('TenantResolverInterface', $error->getMessage());
		}

		// Register the tenant resolver after the runtime and registry have been created.
		$services->instance(TenantResolverInterface::class, new class () implements TenantResolverInterface {
			public function resolve(mixed $user): int|string|null
			{
				return $user instanceof WiringActorUser ? $user->tenant : null;
			}
		});

		$session = $request->session($registry);
		$session->create(['title' => 'Late Bound'], $posts);
		self::assertTrue($session->flush());
		$query = $request->query($posts);
		$row = $query->select($query->field('slug'), $query->field('tenant_id'), $query->field('created_by'))->fetchOne(1);
		self::assertSame(['slug' => 'late-bound', 'tenant_id' => 1, 'created_by' => 'usr-42'], $row);
		self::assertSame(
			['collection' => 'posts', 'record_id' => '1', 'actor_id' => 'usr-42'],
			$pdo->query('SELECT collection, record_id, actor_id FROM audit_logs')->fetch(PDO::FETCH_ASSOC),
		);
	}

	public function testSlugRunsWithoutDataRuntimeProvider(): void
	{
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite driver is required.');
		}

		$services = BuiltinBehaviors::resolver();
		$definitions = new Definitions();
		$definitions->collection('articles')
			->policy(AllowAllPolicy::class)
			->use(Slug::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();

		$registry = $definitions->build($services);

		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec('CREATE TABLE articles (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, slug TEXT NOT NULL UNIQUE)');
		$runtime = (new SqlRuntimeFactory())->create($pdo)->withServices($services)->forUser(null);
		$articles = $registry->getCollection('articles');
		self::assertNotNull($articles);

		$session = $runtime->session($registry);
		$session->create(['title' => 'Needs Runtime'], $articles);
		self::assertTrue($session->flush());
		self::assertSame('needs-runtime', $pdo->query('SELECT slug FROM articles')->fetchColumn());
	}

	public function testExplicitOverridesArePreservedAndSharedClockActorOverridesPropagate(): void
	{
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite driver is required.');
		}

		$fixedTime = new DateTimeImmutable('2026-01-15 08:30:00');
		$customTimestampsClock = new DateTimeImmutable('2020-01-01 00:00:00');

		$sharedClock = new class ($fixedTime) extends Clock {
			public function __construct(public DateTimeImmutable $now)
			{
			}

			public function now(): DateTimeImmutable
			{
				return $this->now;
			}
		};

		$customActorResolver = new class () extends ActorId {
			public function resolve(mixed $user): int|string|null
			{
				return is_array($user) ? ($user['actor'] ?? null) : parent::resolve($user);
			}
		};

		// Explicit Timestamps override passed before register() must NOT be overwritten.
		$overrideTimestamps = new Timestamps(new class ($customTimestampsClock) extends Clock {
			public function __construct(private readonly DateTimeImmutable $now)
			{
			}

			public function now(): DateTimeImmutable
			{
				return $this->now;
			}
		});

		$pdo = $this->createSqlitePdo();
		$services = new SimpleServiceResolver([
			Timestamps::class => $overrideTimestamps,
		]);
		BuiltinBehaviors::register(
			$services,
			tenants: new class () implements TenantResolverInterface {
				public function resolve(mixed $user): int|string|null
				{
					return is_array($user) ? ($user['tenant'] ?? null) : null;
				}
			},
			clock: $sharedClock,
			actors: $customActorResolver,
		);

		self::assertSame($overrideTimestamps, $services->resolve(Timestamps::class));

		$registry = $this->createAllBehaviorsDefinitions()->build($services);
		$posts = $registry->getCollection('posts');
		self::assertNotNull($posts);
		$caller = ['actor' => 'svc-bot', 'tenant' => 5];
		$request = DataRuntime::fromDatabase(Database::fromPdo($pdo), services: $services)->forUser($caller);

		$session = $request->session($registry);
		$session->create(['title' => 'Override Check'], $posts);
		self::assertTrue($session->flush());

		$query = $request->query($posts);
		$row = $query->select($query->field('created_at'), $query->field('created_by'), $query->field('tenant_id'))->fetchOne(1);
		self::assertNotNull($row);
		// Timestamps used explicit override clock (2020), while SoftDeletes/Auditable use sharedClock (2026).
		self::assertEquals($customTimestampsClock, $row['created_at']);
		self::assertSame('svc-bot', $row['created_by']);
		self::assertSame(5, $row['tenant_id']);

		$deleteSession = $request->session($registry);
		$deleteSession->delete($deleteSession->identify($posts, 1));
		self::assertTrue($deleteSession->flush());
		$deleted = $pdo->query('SELECT deleted_at, updated_at FROM posts WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
		self::assertIsArray($deleted);
		self::assertEquals($fixedTime, new DateTimeImmutable($deleted['deleted_at']));
		self::assertEquals($customTimestampsClock, new DateTimeImmutable($deleted['updated_at']));

		// Updating Clock on the resolver later dynamically propagates to factory-built behaviors.
		$later = new DateTimeImmutable('2027-02-02 09:00:00');
		$services->instance(Clock::class, new class ($later) extends Clock {
			public function __construct(private readonly DateTimeImmutable $now)
			{
			}

			public function now(): DateTimeImmutable
			{
				return $this->now;
			}
		});
		$secondSession = $request->session($registry);
		$secondSession->create(['title' => 'Second Post'], $posts);
		self::assertTrue($secondSession->flush());
		$secondDelete = $request->session($registry);
		$secondDelete->delete($secondDelete->identify($posts, 2));
		self::assertTrue($secondDelete->flush());
		$deletedAt = $pdo->query('SELECT deleted_at FROM posts WHERE id = 2')->fetchColumn();
		self::assertIsString($deletedAt);
		self::assertEquals($later, new DateTimeImmutable($deletedAt));
	}

	private function createAllBehaviorsDefinitions(): Definitions
	{
		$definitions = new Definitions();
		$definitions->collection('posts')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();

		$definitions->use(TenantScoped::class);
		$definitions->use(SoftDeletes::class);
		$definitions->use(Timestamps::class);
		$definitions->use(Blameable::class, ['type' => 'string']);
		$definitions->use(Slug::class, ['uniqueBy' => 'tenant_id']);
		$definitions->use(Auditable::class, ['failSilently' => false]);

		return $definitions;
	}

	private function createSqlitePdo(): PDO
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec('CREATE TABLE posts (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			title TEXT NOT NULL,
			tenant_id INTEGER NOT NULL,
			deleted_at TEXT NULL,
			created_at TEXT NOT NULL,
			updated_at TEXT NOT NULL,
			created_by TEXT NULL,
			updated_by TEXT NULL,
			slug TEXT NOT NULL,
			UNIQUE (tenant_id, slug)
		)');
		$pdo->exec('CREATE TABLE audit_logs (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			collection TEXT NOT NULL,
			record_id TEXT NULL,
			action TEXT NOT NULL,
			actor_id TEXT NULL,
			created_at TEXT NOT NULL
		)');

		return $pdo;
	}
}

final class WiringActorUser
{
	public function __construct(
		private readonly string $id,
		public readonly int $tenant,
	) {
	}

	public function getId(): string
	{
		return $this->id;
	}
}
