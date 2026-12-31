<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use ON\Data\Behavior\Auditable;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Behavior\Blameable;
use ON\Data\Behavior\BuiltinBehaviors;
use ON\Data\Behavior\Clock;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\Behavior\Slug;
use ON\Data\Behavior\SoftDeletePermission;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\Behavior\TenantResolverInterface;
use ON\Data\Behavior\TenantScoped;
use ON\Data\Behavior\Timestamps;
use ON\Data\Behavior\WriteBehaviorInterface;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Key;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Operation\QueryScopePlanner;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\HooksInterface;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Planning\Command;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Data\Support\ServiceResolverInterface;
use ON\Data\Support\SimpleServiceResolver;
use ON\Database\Database;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use UnitEnum;

/**
 * Ported standalone SQLite integration suite covering all built-in behaviors
 * (Timestamps, Blameable, SoftDeletes, TenantScoped, Slug, Auditable),
 * warm/cold Registry serialization, custom permissions, and withoutAuthorization().
 */
final class BuiltinBehaviorsIntegrationTest extends TestCase
{
	private PDO $pdo;
	private DataRuntime $runtime;
	private Registry $registry;
	private SimpleServiceResolver $services;
	private BuiltinFrozenClock $clock;
	private BuiltinPreviewBehavior $preview;
	private BuiltinTestUser $admin;
	private BuiltinTestUser $other;

	protected function setUp(): void
	{
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite driver is required.');
		}

		$this->admin = new BuiltinTestUser(7, 1);
		$this->other = new BuiltinTestUser(7, 2);
		$this->clock = new BuiltinFrozenClock();
		$this->preview = new BuiltinPreviewBehavior();
		$this->boot();
	}

	private function boot(?array $cachedRegistryPayload = null): void
	{
		$this->pdo = new PDO('sqlite::memory:');
		$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$this->createSchema($this->pdo);

		$this->services = BuiltinBehaviors::resolver(
			tenants: new BuiltinTenantResolver(),
			clock: $this->clock,
			services: [
				BuiltinPreviewBehavior::class => $this->preview,
			],
		);

		if ($cachedRegistryPayload !== null) {
			$this->registry = Registry::fromArray($cachedRegistryPayload);
		} else {
			$this->registry = $this->buildDefinitions()->build($this->services);
		}

		$this->runtime = DataRuntime::fromDatabase(Database::fromPdo($this->pdo), services: $this->services);
	}

	private function buildDefinitions(): Definitions
	{
		$definitions = new Definitions();
		$definitions->collection('plain')->use(BuiltinPreviewBehavior::class, ['enabled' => true]);

		foreach (['plain', 'posts', 'comments', 'notes'] as $name) {
			$definitions->collection($name)
				->policy(AllowAllPolicy::class)
				->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('title', 'string')->end();
		}

		$definitions->collection('posts')
			->field('parent_id', 'int')->nullable(true)->end()
			->belongsTo('parent', 'posts')->innerKey('parent_id')->outerKey('id')->foreignKey(false)->end()
			->hasMany('comments', 'comments')->innerKey('id')->outerKey('post_id')->end();

		$definitions->collection('comments')
			->field('post_id', 'int')->end()
			->belongsTo('post', 'posts')->innerKey('post_id')->outerKey('id')->foreignKey(false)->end();

		$definitions->collection('notes')
			->field('section', 'string')->nullable(true)->end();

		$definitions->use(TenantScoped::class, only: ['posts', 'comments']);
		$definitions->use(SoftDeletes::class, only: ['posts', 'comments']);
		$definitions->use(Timestamps::class, except: ['plain']);
		$definitions->use(Blameable::class, except: ['plain']);
		$definitions->use(Slug::class, ['uniqueBy' => 'tenant_id'], except: ['plain']);
		$definitions->use(Auditable::class, except: ['plain']);

		$definitions->collection('posts')
			->policy(BuiltinTrashPolicy::class)
			->use(Auditable::class, ['failSilently' => false]);
		$definitions->collection('comments')->policy(BuiltinTrashPolicy::class);
		$definitions->collection('notes')->use(Slug::class, ['from' => ['section', 'title'], 'field' => 'path']);

		return $definitions;
	}

	private function createSchema(PDO $pdo): void
	{
		$pdo->exec('CREATE TABLE plain (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');
		$pdo->exec('CREATE TABLE posts (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			title TEXT NOT NULL,
			parent_id INTEGER NULL,
			tenant_id INTEGER NOT NULL,
			deleted_at TEXT NULL,
			created_at TEXT NOT NULL,
			updated_at TEXT NOT NULL,
			created_by INTEGER NULL,
			updated_by INTEGER NULL,
			slug TEXT NOT NULL,
			UNIQUE (tenant_id, slug)
		)');
		$pdo->exec('CREATE TABLE comments (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			title TEXT NOT NULL,
			post_id INTEGER NOT NULL,
			tenant_id INTEGER NOT NULL,
			deleted_at TEXT NULL,
			created_at TEXT NOT NULL,
			updated_at TEXT NOT NULL,
			created_by INTEGER NULL,
			updated_by INTEGER NULL,
			slug TEXT NOT NULL,
			UNIQUE (tenant_id, slug)
		)');
		$pdo->exec('CREATE TABLE notes (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			title TEXT NOT NULL,
			section TEXT NULL,
			created_at TEXT NOT NULL,
			updated_at TEXT NOT NULL,
			created_by INTEGER NULL,
			updated_by INTEGER NULL,
			path TEXT NOT NULL UNIQUE
		)');
		$pdo->exec('CREATE TABLE audit_logs (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			collection TEXT NOT NULL,
			record_id TEXT NULL,
			action TEXT NOT NULL,
			actor_id TEXT NULL,
			created_at TEXT NOT NULL
		)');
	}

	public function testColdAndWarmRegistrationsRunThroughDataRuntime(): void
	{
		$cached = null;

		foreach ([1, 0] as $expectedDefineCalls) {
			$this->preview = new BuiltinPreviewBehavior();
			$this->boot($cached);
			$cached ??= $this->registry->toArray();

			self::assertSame($expectedDefineCalls, $this->preview->calls);
			self::assertTrue($this->registry->getCollection('audit_logs')?->isHidden());

			$admin = $this->runtime->forUser($this->admin);
			$guest = $this->runtime->forUser(null);

			$this->create($admin, 'posts', ['title' => 'News']);
			$row = $this->get($admin, 'posts', 1);
			self::assertNotNull($row);
			self::assertSame('news', $row['slug']);
			self::assertSame(1, $row['tenant_id']);
			self::assertSame(7, $row['created_by']);
			self::assertEquals($this->clock->now(), $row['created_at']);

			$this->delete($admin, 'posts', 1);
			self::assertNull($this->get($admin, 'posts', 1));
			self::assertSame(
				['insert', 'delete'],
				$this->pdo->query('SELECT action FROM audit_logs ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
			);

			$this->create($guest, 'plain', ['title' => 'Plain']);
			self::assertSame([['id' => 1, 'title' => 'Plain']], $this->list($guest, 'plain'));
			self::assertSame([], $guest->query($this->collection('plain'), permission: BuiltinPreviewAction::Preview)->fetchAll());
		}
	}

	public function testDefinitionsCanCompileWithoutOpeningADatabase(): void
	{
		$factoryCalled = false;
		$services = BuiltinBehaviors::resolver(
			runtime: static function () use (&$factoryCalled): DataRuntime {
				$factoryCalled = true;

				throw new RuntimeException('Database must not be opened during offline build.');
			},
			services: [
				BuiltinPreviewBehavior::class => new BuiltinPreviewBehavior(),
			],
		);

		$registry = $this->buildDefinitions()->build($services);

		self::assertFalse($factoryCalled);
		self::assertTrue($registry->hasCollection('audit_logs'));
		self::assertTrue($registry->getCollection('audit_logs')?->isHidden());
		self::assertTrue($registry->getCollection('posts')?->hasField('slug'));
		self::assertTrue($registry->getCollection('posts')?->hasField('tenant_id'));
		self::assertTrue($registry->getCollection('posts')?->hasField('deleted_at'));
		self::assertTrue($registry->getCollection('posts')?->hasField('created_at'));
		self::assertTrue($registry->getCollection('posts')?->hasField('created_by'));
	}

	public function testServerStampsInsertsAndUpdatesAndRecordsGuestsAsNull(): void
	{
		$admin = $this->runtime->forUser($this->admin);
		$guest = $this->runtime->forUser(null);
		$created = $this->clock->now();
		$this->create($admin, 'notes', [
			'title' => 'Note',
			'created_by' => 999,
			'updated_by' => 999,
			'created_at' => $created->modify('-1 day'),
		]);

		$row = $this->get($guest, 'notes', 1);
		self::assertNotNull($row);
		self::assertSame(7, $row['created_by']);
		self::assertSame(7, $row['updated_by']);
		self::assertEquals($created, $row['created_at']);
		self::assertEquals($created, $row['updated_at']);

		$this->clock->time = $created->modify('+1 hour');
		$this->update($guest, 'notes', 1, ['title' => 'Edited', 'updated_by' => 99]);
		$row = $this->get($guest, 'notes', 1);
		self::assertNotNull($row);
		self::assertSame(7, $row['created_by']);
		self::assertNull($row['updated_by']);
		self::assertEquals($created, $row['created_at']);
		self::assertEquals($this->clock->now(), $row['updated_at']);

		$this->assertDenied(fn () => $this->update($guest, 'notes', 1, ['created_by' => 10]), guest: true);
		$this->assertDenied(fn () => $this->update($guest, 'notes', 1, ['created_at' => $this->clock->now()]), guest: true);

		$this->create($guest, 'notes', ['title' => 'Guest']);
		$guestNote = $this->get($guest, 'notes', 2);
		self::assertNotNull($guestNote);
		self::assertArrayHasKey('created_by', $guestNote);
		self::assertNull($guestNote['created_by']);
	}

	public function testTenantScopesRelatedReadsAndRejectsForgedAndCrossTenantWrites(): void
	{
		$admin = $this->runtime->forUser($this->admin);
		$other = $this->runtime->forUser($this->other);
		$guest = $this->runtime->forUser(null);

		$this->create($admin, 'posts', ['title' => 'Root', 'comments' => [['title' => 'Reply']]]);
		$this->assertDenied(fn () => $this->create($other, 'comments', ['post_id' => 1, 'title' => 'Other']));

		$this->create($other, 'posts', ['title' => 'Root', 'comments' => [['title' => 'Other']]]);
		self::assertSame('root', $this->get($other, 'posts', 2)['slug']);
		$this->assertDenied(fn () => $this->update($other, 'comments', 2, ['post_id' => 1]));

		// Simulate an inconsistent legacy link and check both traversal directions.
		$this->pdo->exec('UPDATE comments SET post_id = 1 WHERE id = 2');
		self::assertSame(
			[['comments' => [['title' => 'Reply', 'tenant_id' => 1]]]],
			$this->list($admin, 'posts', ['comments' => ['title', 'tenant_id']]),
		);
		self::assertSame([['post' => null]], $this->list($other, 'comments', ['post' => ['title']]));
		self::assertNull($this->get($other, 'posts', 1));

		$this->assertDenied(fn () => $this->list($guest, 'posts'), guest: true);
		$this->assertDenied(fn () => $this->create($guest, 'posts', ['title' => 'X']), guest: true);
		$this->assertDenied(fn () => $this->update($other, 'posts', 1, ['title' => 'X']));
		$this->assertDenied(fn () => $this->delete($other, 'posts', 1));
		$this->assertDenied(fn () => $this->update($admin, 'posts', 1, ['tenant_id' => 2]));
		$this->assertDenied(fn () => $this->create($admin, 'posts', ['title' => 'X', 'tenant_id' => 2]));
		$this->assertDenied(fn () => $this->create($admin, 'posts', [
			'title' => 'X',
			'comments' => [['title' => 'Y', 'tenant_id' => 2]],
		]));
		self::assertSame([['title' => 'Root']], $this->list($admin, 'posts', ['title']));
	}

	public function testGlobalSoftDeletesApplyAcrossCollectionsAndSessions(): void
	{
		$definitions = new Definitions();
		$definitions->use(SoftDeletes::class);
		foreach (['articles', 'replies'] as $name) {
			$definitions->collection($name)->primaryKey('id')->field('id', 'int');
			$this->pdo->exec("CREATE TABLE {$name} (id INTEGER PRIMARY KEY, deleted_at TEXT)");
			$this->pdo->exec("INSERT INTO {$name} (id) VALUES (1)");
		}
		$registry = $definitions->build($this->services);
		$writer = $this->runtime->session($registry);
		foreach ($registry->getCollections() as $collection) {
			$writer->delete($writer->identify($collection, 1));
		}
		self::assertTrue($writer->flush());

		$reader = $this->runtime->session($registry);
		foreach ($registry->getCollections() as $collection) {
			self::assertSame([], $reader->query($collection)->fetchAll());
			$trash = SoftDeletes::trashed($this->runtime, $collection);
			self::assertSame([['id' => 1]], $trash->select($trash->field('id'))->fetchAll());
		}
	}

	public function testTrashPermissionsAndRowGuardsAreIndependentOfNormalCrud(): void
	{
		$admin = $this->runtime->forUser($this->admin);
		$other = $this->runtime->forUser($this->other);
		$editor = $this->runtime->forUser(new BuiltinTestUser(8, 1));
		$posts = $this->collection('posts');
		$plain = $this->collection('plain');

		$this->create($admin, 'posts', ['title' => 'Root']);

		$this->assertDenied(fn () => SoftDeletes::forceDelete($admin, $posts, 1));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($admin, $plain, 1));
		$this->assertDenied(fn () => $this->update($editor, 'posts', 1, ['deleted_at' => $this->clock->now()]));

		$this->delete($editor, 'posts', 1);
		$deleted = $this->pdo->query('SELECT deleted_at, updated_by FROM posts WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
		self::assertIsArray($deleted);
		self::assertEquals($this->clock->now(), new DateTimeImmutable($deleted['deleted_at']));
		self::assertSame(8, $deleted['updated_by']);
		self::assertSame([], $this->list($admin, 'posts'));

		$this->assertDenied(fn () => $this->update($editor, 'posts', 1, ['deleted_at' => null]));
		$this->assertDenied(fn () => SoftDeletes::trashed($editor, $posts)->fetchAll());
		$this->assertDenied(fn () => SoftDeletes::restore($editor, $posts, 1));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($editor, $posts, 1));
		self::assertSame([], SoftDeletes::trashed($other, $posts)->fetchAll());
		$this->assertDenied(fn () => SoftDeletes::restore($other, $posts, 1));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($other, $posts, 1));

		$trashedQuery = SoftDeletes::trashed($admin, $posts);
		self::assertSame([['id' => 1]], $trashedQuery->select($trashedQuery->field('id'))->fetchAll());
		self::assertTrue(SoftDeletes::restore($admin, $posts, 1));
		self::assertSame(['deleted_at' => null], $this->get($editor, 'posts', 1, ['deleted_at']));

		$this->delete($editor, 'posts', 1);
		self::assertTrue(SoftDeletes::forceDelete($admin, $posts, 1));
		self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn());
		self::assertSame(
			['insert', 'delete', 'Restore', 'delete', 'ForceDelete'],
			$this->pdo->query('SELECT action FROM audit_logs ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
		);
	}

	public function testEachTrashPermissionCoversOnlyItsOwnOperation(): void
	{
		$admin = $this->runtime->forUser($this->admin);
		$viewer = $this->runtime->forUser(new BuiltinTestUser(9, 1, permission: SoftDeletePermission::ViewTrashed));
		$restorer = $this->runtime->forUser(new BuiltinTestUser(10, 1, permission: SoftDeletePermission::Restore));
		$purger = $this->runtime->forUser(new BuiltinTestUser(11, 1, permission: SoftDeletePermission::ForceDelete));
		$posts = $this->collection('posts');

		foreach (['Visible', 'Protected'] as $title) {
			$this->create($admin, 'posts', ['title' => $title]);
		}
		$this->assertDenied(fn () => $this->delete($purger, 'posts', 1));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($purger, $posts, 1));
		$this->delete($admin, 'posts', 1);
		$this->delete($admin, 'posts', 2);

		$this->assertDenied(fn () => $this->list($viewer, 'posts'));
		self::assertSame([['title' => 'Visible']], SoftDeletes::trashed($viewer, $posts)->fetchAll());
		$this->assertDenied(fn () => $this->projection($viewer, 'posts', ['tenant_id'], SoftDeletePermission::ViewTrashed)->fetchAll());
		$this->assertDenied(fn () => SoftDeletes::restore($viewer, $posts, 1));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($restorer, $posts, 1));
		$this->assertDenied(fn () => SoftDeletes::restore($restorer, $posts, 2));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($purger, $posts, 2));

		self::assertTrue(SoftDeletes::restore($restorer, $posts, 1));
		$this->assertDenied(fn () => $this->update($restorer, 'posts', 1, ['title' => 'Edited']));
		self::assertSame(
			['title' => 'Visible', 'updated_by' => 10, 'deleted_at' => null],
			$this->get($admin, 'posts', 1, ['title', 'updated_by', 'deleted_at']),
		);

		$this->delete($admin, 'posts', 1);
		self::assertTrue(SoftDeletes::forceDelete($purger, $posts, 1));
		$q = SoftDeletes::trashed($admin, $posts);
		self::assertSame([['title' => 'Protected']], $q->select($q->field('title'))->fetchAll());
	}

	public function testUnansweredPermissionCannotFallBackToAnAllowedCrudMethod(): void
	{
		$definitions = $this->buildDefinitions();
		$definitions->collection('posts')->policy(BuiltinCrudOnlyPolicy::class);
		$registry = $definitions->build($this->services);
		$posts = $registry->getCollection('posts');
		self::assertNotNull($posts);
		$admin = $this->runtime->forUser($this->admin);

		$session = $admin->session($registry);
		$session->create(['title' => 'Original'], $posts);
		$session->flush();

		$updateSession = $admin->session($registry);
		$updateSession->update(['title' => 'Edited'], $posts)->identity($posts->getKey(1));
		$updateSession->flush();

		$query = $admin->query($posts);
		self::assertSame([['title' => 'Edited']], $query->select($query->field('title'))->fetchAll());

		$deleteSession = $admin->session($registry);
		$deleteSession->delete($deleteSession->identify($posts, 1));
		$deleteSession->flush();

		$this->assertDenied(fn () => SoftDeletes::trashed($admin, $posts)->fetchAll());
		$this->assertDenied(fn () => SoftDeletes::restore($admin, $posts, 1));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($admin, $posts, 1));
	}

	public function testBehaviorActionsRejectUnrelatedKeysAndWritePayloads(): void
	{
		$admin = $this->runtime->forUser($this->admin);
		$posts = $this->collection('posts');

		$this->create($admin, 'posts', ['title' => 'Item']);
		$this->delete($admin, 'posts', 1);

		// ViewTrashed maps to List, so keyed reads and writes are rejected.
		$this->assertDenied(fn () => SoftDeletes::trashed($admin, $posts)->fetchOne(1));
		$this->assertDenied(fn () => $admin->session($this->registry)->perform($posts, SoftDeletePermission::ViewTrashed, 1));

		// Write permissions cannot be used on SelectQuery.
		$this->assertDenied(fn () => $admin->query($posts, permission: SoftDeletePermission::Restore)->fetchAll());
		$this->assertDenied(fn () => $admin->query($posts, permission: SoftDeletePermission::ForceDelete)->fetchAll());


		// Attaching caller write data to a Restore operation is rejected.
		$this->assertDenied(function () use ($admin, $posts): void {
			$session = $admin->session($this->registry);
			$session->perform($posts, SoftDeletePermission::Restore, 1, ['title' => 'Edited']);
			$session->flush();
		});
	}

	public function testTrashViewRequiresExplicitCoverageForRestrictedRelations(): void
	{
		$admin = $this->runtime->forUser($this->admin);
		$this->create($admin, 'posts', ['title' => 'Post', 'comments' => [['title' => 'Reply']]]);
		$this->delete($admin, 'posts', 1);

		$viewerUser = new BuiltinTestUser(9, 1, permission: SoftDeletePermission::ViewTrashed);
		$viewer = $this->runtime->forUser($viewerUser);
		$fields = ['comments' => ['title']];
		$this->assertDenied(fn () => $this->projection($viewer, 'posts', $fields, SoftDeletePermission::ViewTrashed)->fetchAll());

		$viewerUser->includeComments = true;
		self::assertSame([['comments' => [['title' => 'Reply']]]], $this->projection($viewer, 'posts', $fields, SoftDeletePermission::ViewTrashed)->fetchAll());
		$this->assertDenied(fn () => $this->projection($viewer, 'posts', ['comments' => ['tenant_id']], SoftDeletePermission::ViewTrashed)->fetchAll());
		$this->assertDenied(fn () => $this->list($viewer, 'comments', ['title']));
	}

	public function testPerformViewTrashedWithSelfRelationAppliesOrdinaryScopeToNestedParent(): void
	{
		$admin = $this->runtime->forUser($this->admin);
		$this->create($admin, 'posts', ['title' => 'Live Parent']);
		$this->create($admin, 'posts', ['title' => 'Trashed Parent']);
		$this->create($admin, 'posts', ['title' => 'Child Of Live', 'parent_id' => 1]);
		$this->create($admin, 'posts', ['title' => 'Child Of Trashed', 'parent_id' => 2]);

		$this->delete($admin, 'posts', 2);
		$this->delete($admin, 'posts', 3);
		$this->delete($admin, 'posts', 4);

		$trashed = $this->projection(
			$admin,
			'posts',
			['id', 'title', 'parent' => ['id', 'title']],
			SoftDeletePermission::ViewTrashed,
		)->fetchAll();

		$byTitle = array_column($trashed, null, 'title');
		self::assertArrayNotHasKey('Live Parent', $byTitle);
		self::assertSame(['id' => 1, 'title' => 'Live Parent'], $byTitle['Child Of Live']['parent']);
		self::assertNull($byTitle['Child Of Trashed']['parent']);
	}

	public function testSlugsHandleStoredPendingAndSelfCollisionsAndPartialChanges(): void
	{
		$admin = $this->runtime->forUser($this->admin);
		$guest = $this->runtime->forUser(null);

		$this->create($admin, 'posts', ['title' => 'Olá, Mundo!', 'comments' => [['title' => 'Hi'], ['title' => 'Hi']]]);
		self::assertSame(['hi', 'hi-2'], array_column($this->list($admin, 'comments', ['slug']), 'slug'));

		$this->create($admin, 'posts', ['title' => 'Ola Mundo']);
		$this->update($admin, 'posts', 2, ['title' => 'OLA MUNDO']);
		self::assertSame(['ola-mundo', 'ola-mundo-2'], array_column($this->list($admin, 'posts', ['slug']), 'slug'));

		$this->delete($admin, 'posts', 1);
		$this->create($admin, 'posts', ['title' => 'ola mundo']);
		self::assertSame('ola-mundo-3', $this->get($admin, 'posts', 3)['slug']);

		$this->create($guest, 'notes', ['title' => 'News', 'section' => 'Tech']);
		$this->update($guest, 'notes', 1, ['title' => 'New version']);
		self::assertSame('tech-new-version', $this->get($guest, 'notes', 1)['path']);
		$this->assertDenied(fn () => $this->update($guest, 'notes', 1, ['path' => 'forged']), guest: true);
	}

	public function testStrictLogsShareFlushAndResolveGeneratedIdsWhileOptionalLogsFollowCommit(): void
	{
		$transactions = [];
		$this->pdo->sqliteCreateFunction('capture_transaction', function ($collection) use (&$transactions): void {
			$transactions[] = [(string) $collection, $this->pdo->inTransaction()];
		});
		$this->pdo->exec(
			'CREATE TRIGGER audit_insert BEFORE INSERT ON audit_logs '
			. 'BEGIN SELECT capture_transaction(NEW.collection); END'
		);

		$admin = $this->runtime->forUser($this->admin);
		$session = $admin->session($this->registry);
		$session->on(ReportHook::BeforeCommit, static function (array $outcomes): void {
			self::assertCount(2, $outcomes);
		});
		$session->create([
			'title' => 'Post',
			'comments' => [['title' => 'Reply']],
		], $this->collection('posts'));
		self::assertTrue($session->flush());
		self::assertSame([['posts', true], ['comments', false]], $transactions);
		self::assertSame(
			['posts', 'comments'],
			$this->pdo->query('SELECT collection FROM audit_logs ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
		);
		self::assertSame(
			['1', '1'],
			$this->pdo->query('SELECT record_id FROM audit_logs ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
		);
		self::assertSame(
			['7', '7'],
			$this->pdo->query('SELECT actor_id FROM audit_logs ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
		);

		$this->update($admin, 'posts', 1, ['title' => 'Revision']);
		self::assertSame('update', $this->pdo->query('SELECT action FROM audit_logs WHERE id = 3')->fetchColumn());
	}

	public function testAuditFailureAbortsStrictGraphButNotBestEffortWrite(): void
	{
		$this->pdo->exec('DROP TABLE audit_logs');
		$admin = $this->runtime->forUser($this->admin);
		$guest = $this->runtime->forUser(null);

		try {
			$this->create($admin, 'posts', ['title' => 'Root', 'comments' => [['title' => 'Reply']]]);
			self::fail('Expected strict audit failure.');
		} catch (Throwable $error) {
			self::assertStringContainsString('audit_logs', $error->getMessage());
		}

		self::assertFalse($this->pdo->inTransaction());
		self::assertSame([], $this->list($admin, 'posts'));
		self::assertSame([], $this->list($admin, 'comments'));

		$this->create($guest, 'notes', ['title' => 'Still committed']);
		self::assertSame('Still committed', $this->get($guest, 'notes', 1)['title']);
	}

	public function testValidationRollsBackStrictLogAndSkipsOptionalAudit(): void
	{
		$attempts = [];
		$this->pdo->sqliteCreateFunction('capture_attempt', static function ($collection) use (&$attempts): void {
			$attempts[] = (string) $collection;
		});
		$this->pdo->exec(
			'CREATE TRIGGER audit_attempt BEFORE INSERT ON audit_logs '
			. 'BEGIN SELECT capture_attempt(NEW.collection); END'
		);

		$admin = $this->runtime->forUser($this->admin);

		$session = $admin->session($this->registry);
		$session->on(ReportHook::BeforeCommit, BuiltinTitleRequiredValidator::validate(...));
		$session->create(['title' => 'Root', 'comments' => [['title' => '']]], $this->collection('posts'));

		try {
			$session->flush();
			self::fail('Expected invalid child.');
		} catch (BuiltinValidationException $error) {
			self::assertStringContainsString('title', $error->getMessage());
		}

		self::assertSame(['posts'], $attempts);
		foreach (['posts', 'comments', 'audit_logs'] as $table) {
			self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn());
		}
	}

	public function testMultiRootFlushValidatesAllRootsAndRollsBackStrictLogs(): void
	{
		$admin = $this->runtime->forUser($this->admin);
		$posts = $this->collection('posts');
		$notes = $this->collection('notes');

		// A valid root with strict audit and an invalid root must roll back together.
		$failingSession = $admin->session($this->registry);
		$failingSession->on(ReportHook::BeforeCommit, BuiltinTitleRequiredValidator::validate(...));
		$failingSession->create(['title' => 'Valid Post'], $posts);
		$failingSession->create(['title' => '   '], $notes);

		try {
			$failingSession->flush();
			self::fail('Expected multi-root validation failure.');
		} catch (BuiltinValidationException $error) {
			self::assertStringContainsString('title', $error->getMessage());
		}

		self::assertFalse($this->pdo->inTransaction());
		foreach (['posts', 'notes', 'audit_logs'] as $table) {
			self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn());
		}

	}

	public function testRetryWithAuditFirstRecomputesTenantSlugsAndStampsOnlyOnce(): void
	{
		$definitions = new Definitions();
		$definitions->collection('posts')
			->primaryKey('id')
			->policy(BuiltinTrashPolicy::class)
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->use(Auditable::class, ['failSilently' => false])
			->use(Slug::class, ['uniqueBy' => 'tenant_id'])
			->use(Blameable::class)
			->use(Timestamps::class)
			->use(SoftDeletes::class)
			->use(TenantScoped::class);
		$posts = $definitions->build($this->services)->getCollection('posts');
		$request = $this->runtime->forUser($this->admin);
		$session = $request->session();
		$session->create(['title' => 'Same'], $posts);
		$session->create(['title' => 'Same'], $posts);
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame(0, $this->pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn());
		self::assertSame(0, $this->pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn());
		self::assertTrue($session->flush());
		self::assertSame(['same', 'same-2'], $this->pdo->query('SELECT slug FROM posts ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));

		$delete = $this->runtime->forUser(new BuiltinTestUser(8, 1))->session();
		$delete->delete($delete->identify($posts, 1));
		self::assertTrue($delete->flush());
		self::assertSame(8, $this->pdo->query('SELECT updated_by FROM posts WHERE id = 1 AND deleted_at IS NOT NULL')->fetchColumn());
		self::assertTrue(SoftDeletes::restore($request, $posts, 1));
		self::assertSame(7, $this->pdo->query('SELECT updated_by FROM posts WHERE id = 1 AND deleted_at IS NULL')->fetchColumn());
		self::assertSame(['insert', 'insert', 'delete', 'Restore'], $this->pdo->query('SELECT action FROM audit_logs ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
	}

	public function testMultiRootFlushPreservesPerRootPermissions(): void
	{
		$admin = $this->runtime->forUser($this->admin);
		$posts = $this->collection('posts');
		$this->create($admin, 'posts', ['title' => 'Live One']);
		$this->create($admin, 'posts', ['title' => 'Trashed Two']);
		$this->delete($admin, 'posts', 2);

		$mixed = $admin->session($this->registry);
		$mixed->update(['title' => 'Live One Edited'], $posts)->identity($posts->getKey(1));
		$mixed->perform($posts, SoftDeletePermission::Restore, 2);
		self::assertTrue($mixed->flush());

		self::assertSame('Live One Edited', $this->get($admin, 'posts', 1)['title']);
		self::assertNull($this->get($admin, 'posts', 2)['deleted_at']);
		self::assertSame(
			[
				['record_id' => '1', 'action' => 'insert'],
				['record_id' => '2', 'action' => 'insert'],
				['record_id' => '2', 'action' => 'delete'],
				['record_id' => '1', 'action' => 'update'],
				['record_id' => '2', 'action' => 'Restore'],
			],
			$this->pdo->query('SELECT record_id, action FROM audit_logs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
		);
	}

	public function testWithoutAuthorizationEnforcesAllBuiltInBehaviors(): void
	{
		$created = $this->clock->now();
		$bobUser = new BuiltinTestUser(8, 1);
		$adminTrusted = $this->runtime->forUser($this->admin)->withoutAuthorization();
		$bobTrusted = $this->runtime->forUser($bobUser)->withoutAuthorization();
		$otherTrusted = $this->runtime->forUser($this->other)->withoutAuthorization();
		$guestTrusted = $this->runtime->withoutAuthorization();
		$posts = $this->collection('posts');

		// Scope planner keeps behavior scopes and omits policy.* when includePolicies is false.
		$viewer = new BuiltinTestUser(9, 1, permission: SoftDeletePermission::ViewTrashed);
		$planner = new QueryScopePlanner(new BehaviorResolver($this->services), new PolicyResolver($this->services));
		$withPolicies = $planner->plan(ScopeSet::empty(), [$posts], $viewer);
		$withoutPolicies = $planner->plan(ScopeSet::empty(), [$posts], $viewer, includePolicies: false);
		self::assertSame(['scope.tenant', 'scope.live', 'policy.unprotected'], array_column($withPolicies->getScopes()->forCollection($posts), 'name'));
		self::assertSame(['scope.tenant', 'scope.live'], array_column($withoutPolicies->getScopes()->forCollection($posts), 'name'));

		// TenantScoped: missing tenant denied, cross-tenant isolated, forged tenant_id and cross-tenant FK rejected.
		$this->assertDenied(fn () => $this->list($guestTrusted, 'posts'), guest: true);
		$this->assertDenied(fn () => $this->create($guestTrusted, 'posts', ['title' => 'No tenant']), guest: true);

		$this->create($adminTrusted, 'posts', [
			'title' => 'Olá Mundo',
			'comments' => [['title' => 'First']],
		]);
		$this->create($bobTrusted, 'posts', ['title' => 'Ola Mundo']);
		$this->create($otherTrusted, 'posts', ['title' => 'Ola Mundo']);

		// Slug collisions grouped by tenant_id + forged slug rejected.
		self::assertSame(['ola-mundo', 'ola-mundo-2'], array_column($this->list($adminTrusted, 'posts', ['slug']), 'slug'));
		self::assertSame('ola-mundo', $this->get($otherTrusted, 'posts', 3, ['slug'])['slug']);
		$this->assertDenied(fn () => $this->create($adminTrusted, 'posts', ['title' => 'Bad', 'slug' => 'forged']));
		$this->assertDenied(fn () => $this->update($adminTrusted, 'posts', 1, ['slug' => 'forged']));

		// Cross-tenant read/update/delete, forged tenant_id, and cross-tenant FK rejected even under withoutAuthorization().
		self::assertNull($this->get($otherTrusted, 'posts', 1, ['id']));
		$this->assertDenied(fn () => $this->update($otherTrusted, 'posts', 1, ['title' => 'Hacked']));
		$this->assertDenied(fn () => $this->delete($otherTrusted, 'posts', 1));
		$this->assertDenied(fn () => $this->create($adminTrusted, 'posts', ['title' => 'Forge', 'tenant_id' => 2]));
		$this->assertDenied(fn () => $this->update($adminTrusted, 'posts', 1, ['tenant_id' => 2]));
		$this->assertDenied(fn () => $this->create($adminTrusted, 'posts', [
			'title' => 'Forge Child',
			'comments' => [['title' => 'Child', 'tenant_id' => 2]],
		]));
		$this->assertDenied(fn () => $this->create($otherTrusted, 'comments', ['post_id' => 1, 'title' => 'Cross FK']));
		$this->create($otherTrusted, 'comments', ['post_id' => 3, 'title' => 'Tenant 2 comment']);
		$this->assertDenied(fn () => $this->update($otherTrusted, 'comments', 2, ['post_id' => 1]));

		// SoftDeletes: direct deleted_at writes rejected; ordinary delete soft-deletes; trash permissions still scope tenant & trashed.
		$this->assertDenied(fn () => $this->create($adminTrusted, 'posts', ['title' => 'Pre-deleted', 'deleted_at' => $created]));
		$this->assertDenied(fn () => $this->update($adminTrusted, 'posts', 1, ['deleted_at' => $created]));
		$this->delete($bobTrusted, 'posts', 2);
		self::assertIsString($this->pdo->query('SELECT deleted_at FROM posts WHERE id = 2')->fetchColumn());
		self::assertNull($this->get($bobTrusted, 'posts', 2, ['id']));
		$this->assertDenied(fn () => $this->update($bobTrusted, 'posts', 2, ['title' => 'Dead']));
		$otherTrashed = SoftDeletes::trashed($otherTrusted, $posts);
		self::assertSame([], $otherTrashed->select($otherTrashed->field('id'))->fetchAll());
		$this->assertDenied(fn () => SoftDeletes::restore($otherTrusted, $posts, 2));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($otherTrusted, $posts, 2));

		// Restore and forceDelete succeed under withoutAuthorization() for same-tenant trashed row (even for user without trash policy permission).
		self::assertTrue(SoftDeletes::restore($bobTrusted, $posts, 2));
		self::assertSame('Ola Mundo', $this->get($bobTrusted, 'posts', 2, ['title'])['title']);
		$this->assertDenied(fn () => SoftDeletes::restore($bobTrusted, $posts, 2));
		$this->delete($bobTrusted, 'posts', 2);
		self::assertTrue(SoftDeletes::forceDelete($bobTrusted, $posts, 2));
		self::assertFalse($this->pdo->query('SELECT id FROM posts WHERE id = 2')->fetchColumn());

		// Timestamps & Blameable remain enforced under withoutAuthorization().
		$this->create($adminTrusted, 'notes', [
			'title' => 'Note 1',
			'created_by' => 999,
			'updated_by' => 999,
			'created_at' => $created->modify('-1 day'),
		]);
		$note = $this->get($guestTrusted, 'notes', 1);
		self::assertSame(7, $note['created_by']);
		self::assertEquals($created, $note['created_at']);

		$this->clock->time = $created->modify('+1 hour');
		$this->update($guestTrusted, 'notes', 1, ['title' => 'Edited']);
		$note = $this->get($guestTrusted, 'notes', 1);
		self::assertSame(7, $note['created_by']);
		self::assertNull($note['updated_by']);
		self::assertEquals($this->clock->now(), $note['updated_at']);
		$this->assertDenied(fn () => $this->update($guestTrusted, 'notes', 1, ['created_by' => 1]), guest: true);
		$this->assertDenied(fn () => $this->update($guestTrusted, 'notes', 1, ['created_at' => $this->clock->now()]), guest: true);
	}

	public function testAuditableValidationAndCompositeKeyRules(): void
	{
		$badOption = new Definitions();
		$badOption->collection('items')->use(Auditable::class, ['failSilently' => 'yes'])->primaryKey('id')->field('id', 'int')->end();

		try {
			$badOption->build(BuiltinBehaviors::resolver());
			self::fail('Expected non-boolean failSilently to fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('failSilently', $error->getMessage());
		}

		$selfAudit = new Definitions();
		$selfAudit->collection(Auditable::LOG_COLLECTION)->use(Auditable::class)->primaryKey('id')->field('id', 'int')->end();

		try {
			$selfAudit->build(BuiltinBehaviors::resolver());
			self::fail('Expected self-auditing audit_logs to fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('audit itself', $error->getMessage());
		}

		// Composite primary key known before execution encodes JSON record_id in strict audit.
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec('CREATE TABLE memberships (org_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role TEXT NOT NULL, PRIMARY KEY (org_id, user_id))');
		$pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, collection TEXT NOT NULL, record_id TEXT NULL, action TEXT NOT NULL, actor_id TEXT NULL, created_at TEXT NOT NULL)');

		$runtime = DataRuntime::fromDatabase(Database::fromPdo($pdo));
		$services = BuiltinBehaviors::resolver(clock: $this->clock);
		$defs = new Definitions();
		$defs->collection('memberships')
			->policy(AllowAllPolicy::class)
			->use(Auditable::class, ['failSilently' => false])
			->primaryKey('org_id', 'user_id')
			->field('org_id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('role', 'string')->end();

		$registry = $defs->build($services);
		$request = $runtime->withServices($services)->forUser($this->admin);
		$session = $request->session($registry);
		$session->create(['org_id' => 10, 'user_id' => 20, 'role' => 'admin'], $registry->getCollection('memberships'));
		$session->flush();

		$recordId = $pdo->query('SELECT record_id FROM audit_logs WHERE id = 1')->fetchColumn();
		self::assertSame('{"org_id":10,"user_id":20}', $recordId);

		// Strict audit rejects composite key with unresolved ValueRef before execution.
		$defsAuto = new Definitions();
		$defsAuto->collection('composite_auto')
			->policy(AllowAllPolicy::class)
			->use(Auditable::class, ['failSilently' => false])
			->primaryKey('tenant_id', 'seq')
			->field('tenant_id', 'int')->end()
			->field('seq', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();
		$pdo->exec('CREATE TABLE composite_auto (tenant_id INTEGER NOT NULL, seq INTEGER, name TEXT NOT NULL)');
		$regAuto = $defsAuto->build($services);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('composite keys');
		$autoSession = $request->session($regAuto);
		$autoSession->create(['tenant_id' => 1, 'name' => 'A'], $regAuto->getCollection('composite_auto'));
		$autoSession->flush();
	}

	public function testStrictAuditAppendIsNonRecursiveEvenWithRegistryBehavior(): void
	{
		$spy = new BuiltinCommandSpyRegistryBehavior();
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');
		$pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, collection TEXT NOT NULL, record_id TEXT NULL, action TEXT NOT NULL, actor_id TEXT NULL, created_at TEXT NOT NULL)');

		$runtime = (new SqlRuntimeFactory())->create($pdo);
		$services = BuiltinBehaviors::resolver(
			clock: $this->clock,
			services: [BuiltinCommandSpyRegistryBehavior::class => $spy],
		);

		$defs = new Definitions();
		$defs->use(BuiltinCommandSpyRegistryBehavior::class);
		$defs->collection('items')
			->policy(AllowAllPolicy::class)
			->use(Auditable::class, ['failSilently' => false])
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();

		$registry = $defs->build($services);
		$request = $runtime->withServices($services)->forUser($this->admin);
		$session = $request->session($registry);
		$session->create(['title' => 'First'], $registry->getCollection('items'));
		self::assertTrue($session->flush());
		self::assertSame(['items'], $spy->commandCollections);
		self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn());
	}

	private function collection(string $name): CollectionInterface
	{
		$collection = $this->registry->getCollection($name);
		self::assertNotNull($collection);

		return $collection;
	}

	/** @param array<int|string, mixed> $fields */
	private function projection(DataRuntime $runtime, string $name, array $fields = ['*'], ?UnitEnum $permission = null): SelectQuery
	{
		$query = $runtime->query($this->collection($name), $permission);
		if ($fields === ['*']) {
			return $query;
		}
		$selected = [];
		foreach ($fields as $key => $value) {
			$field = is_int($key) ? $value : $key;
			if ($query->getCollection()->hasRelation($field)) {
				$relation = $query->relation($field);
				$children = is_array($value) ? $value : ['*'];
				$relation->select(...($children === ['*'] ? [$relation->all()] : $children));
			} else {
				$selected[] = $field === '*' ? $query->all() : $query->field($field);
			}
		}
		if ($selected === []) {
			$query->getSelections()->clearDefault();
		} else {
			$query->select(...$selected);
		}

		return $query;
	}

	/**
	 * @param array<int|string, mixed> $fields
	 * @return array<string, mixed>|null
	 */
	private function get(DataRuntime $runtime, string $name, int|Key $id, array $fields = ['*']): ?array
	{
		/** @var array<string, mixed>|null */
		return $this->projection($runtime, $name, $fields)->fetchOne($id);
	}

	/**
	 * @param array<int|string, mixed> $fields
	 * @return list<array<string, mixed>>
	 */
	private function list(DataRuntime $runtime, string $name, array $fields = ['*']): array
	{
		/** @var list<array<string, mixed>> */
		return $this->projection($runtime, $name, $fields)->fetchAll();
	}

	/** @param array<string, mixed> $data */
	private function create(DataRuntime $runtime, string $name, array $data): void
	{
		$session = $runtime->session($this->registry);
		$session->create($data, $this->collection($name));

		self::assertTrue($session->flush());
	}

	/** @param array<string, mixed> $data */
	private function update(DataRuntime $runtime, string $name, int|Key $id, array $data): void
	{
		$collection = $this->collection($name);
		$session = $runtime->session($this->registry);
		$session->update($data, $collection)->identity($collection->getKey($id));

		self::assertTrue($session->flush());
	}

	private function delete(DataRuntime $runtime, string $name, int|Key $id): void
	{
		$session = $runtime->session($this->registry);
		$session->delete($session->identify($this->collection($name), $id));

		self::assertTrue($session->flush());
	}

	private function assertDenied(Closure $call, bool $guest = false): void
	{
		try {
			$call();
			self::fail('Expected AccessDeniedException.');
		} catch (AccessDeniedException $error) {
			self::assertSame($guest, $error->isGuest());
		}
	}
}

final class BuiltinTestUser
{
	public function __construct(
		private readonly int $id,
		public readonly int|string|null $tenant,
		public readonly ?UnitEnum $permission = null,
		public bool $includeComments = false,
	) {
	}

	public function getId(): int
	{
		return $this->id;
	}
}

final class BuiltinTenantResolver implements TenantResolverInterface
{
	public function resolve(mixed $user): int|string|null
	{
		return $user instanceof BuiltinTestUser ? $user->tenant : null;
	}
}

final class BuiltinFrozenClock extends Clock
{
	public DateTimeImmutable $time;

	public function __construct()
	{
		$this->time = new DateTimeImmutable('2026-06-01 12:00:00');
	}

	public function now(): DateTimeImmutable
	{
		return $this->time;
	}
}

enum BuiltinPreviewAction
{
	case Preview;
	case EmptyUpdate;
	case Unknown;
}

final class BuiltinPreviewBehavior extends Behavior
{
	public int $calls = 0;

	public ?OperationContext $context = null;

	public static function define(Collection $collection, array $options, ServiceResolverInterface $services): void
	{
		$handler = $services->resolve(self::class);
		$handler->calls++;
	}

	public function operationFor(UnitEnum $permission, array $options): ?Action
	{
		if (! ($options['enabled'] ?? false)) {
			return null;
		}

		return match ($permission) {
			BuiltinPreviewAction::Preview => Action::List,
			BuiltinPreviewAction::EmptyUpdate => Action::Update,
			default => null,
		};
	}

	public function operationScope(OperationContext $context, ScopeContext $scope, array $options): Scope
	{
		$this->context = $context;
		$title = $context->permission === BuiltinPreviewAction::Preview ? 'Draft' : 'Plain';

		return new Scope('preview', static fn (FieldSourceInterface $row) => x()->eq($row->field('title'), $title));
	}
}

final class BuiltinTrashPolicy extends AbstractPolicy
{
	public function before(OperationContext $context): ?bool
	{
		if ($context->user instanceof BuiltinTestUser && $context->user->permission !== null) {
			return $context->permission === $context->user->permission ? true : null;
		}

		return $context->permission instanceof Action
			|| ($context->user instanceof BuiltinTestUser && $context->user->getId() === 7);
	}

	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		if (! $user instanceof BuiltinTestUser || $user->permission === null) {
			return null;
		}

		return new Scope(
			'unprotected',
			static fn (FieldSourceInterface $row) => x()->neq($row->field('title'), 'Protected'),
		);
	}

	public function readableFields(OperationContext $context): array
	{
		if (! $context->user instanceof BuiltinTestUser || $context->user->permission !== SoftDeletePermission::ViewTrashed) {
			return ['*'];
		}

		return $context->permission === SoftDeletePermission::ViewTrashed ? ['title', 'comments'] : ['title'];
	}

	public function covers(OperationContext $context): array
	{
		return $context->permission === SoftDeletePermission::ViewTrashed
			&& $context->user instanceof BuiltinTestUser
			&& $context->user->includeComments
			? ['comments']
			: [];
	}

	public function writableFields(OperationContext $context): array
	{
		return $context->user instanceof BuiltinTestUser && $context->user->permission === null ? ['*'] : [];
	}
}

final class BuiltinCrudOnlyPolicy extends AbstractPolicy
{
	public function list(OperationContext $context): bool
	{
		return true;
	}

	public function create(OperationContext $context): bool
	{
		return true;
	}

	public function update(OperationContext $context): bool
	{
		return true;
	}

	public function delete(OperationContext $context): bool
	{
		return true;
	}
}

final class BuiltinValidationException extends RuntimeException
{
}

final class BuiltinTitleRequiredValidator
{
	/** @param list<Outcome> $outcomes */
	public static function validate(array $outcomes): void
	{
		foreach ($outcomes as $outcome) {
			$values = $outcome->command->values->getAll();
			if (array_key_exists('title', $values) && trim((string) $values['title']) === '') {
				throw new BuiltinValidationException('Field title is required.');
			}
		}
	}
}

final class BuiltinCommandSpyRegistryBehavior extends RegistryBehavior implements WriteBehaviorInterface
{
	/** @var list<string> */
	public array $commandCollections = [];

	public function register(HooksInterface $hooks, CollectionInterface $collection, array $options, mixed $user, DataRuntime $runtime): void
	{
		$hooks->on(CommandHook::BeforeExecute, function (Command $command): void {
			$this->commandCollections[] = $command->getCollection()->getName();
		});
	}
}
