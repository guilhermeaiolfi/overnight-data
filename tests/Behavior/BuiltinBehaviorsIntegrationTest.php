<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use ON\Data\Behavior\Auditable;
use ON\Data\Behavior\Behavior;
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
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use function ON\Data\Query\x;
use ON\Data\Repository\RepositoryManager;
use ON\Data\Repository\WriteValidatorInterface;
use ON\Data\Support\SimpleServiceResolver;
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
	private RepositoryManager $repository;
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

	private function boot(?array $cachedRegistryPayload = null, ?WriteValidatorInterface $validator = null): void
	{
		$this->pdo = new PDO('sqlite::memory:');
		$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$this->createSchema($this->pdo);

		$this->runtime = (new SqlRuntimeFactory())->create($this->pdo);
		$this->services = BuiltinBehaviors::resolver(
			runtime: $this->runtime,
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

		$this->repository = RepositoryManager::fromRuntime(
			$this->registry,
			$this->runtime,
			$this->services,
			$validator ?? new BuiltinTitleRequiredValidator(),
		);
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

	public function testColdAndWarmRegistrationsRunThroughTheRepository(): void
	{
		$cached = null;

		foreach ([1, 0] as $expectedDefineCalls) {
			$this->preview = new BuiltinPreviewBehavior();
			$this->boot($cached);
			$cached ??= $this->registry->toArray();

			self::assertSame($expectedDefineCalls, $this->preview->calls);
			self::assertTrue($this->registry->getCollection('audit_logs')?->isHidden());

			$this->repository->create('posts', ['title' => 'News'], $this->admin);
			$row = $this->repository->get('posts', 1, user: $this->admin);
			self::assertNotNull($row);
			self::assertSame('news', $row['slug']);
			self::assertSame(1, $row['tenant_id']);
			self::assertSame(7, $row['created_by']);
			self::assertEquals($this->clock->now(), $row['created_at']);

			$this->repository->delete('posts', 1, $this->admin);
			self::assertNull($this->repository->get('posts', 1, user: $this->admin));
			self::assertSame(
				['insert', 'delete'],
				$this->pdo->query('SELECT action FROM audit_logs ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
			);

			$this->repository->create('plain', ['title' => 'Plain']);
			self::assertSame([['id' => 1, 'title' => 'Plain']], $this->repository->list('plain'));
			self::assertSame([], $this->repository->perform('plain', BuiltinPreviewAction::Preview));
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
		$created = $this->clock->now();
		$this->repository->create('notes', [
			'title' => 'Note',
			'created_by' => 999,
			'updated_by' => 999,
			'created_at' => $created->modify('-1 day'),
		], $this->admin);

		$row = $this->repository->get('notes', 1);
		self::assertNotNull($row);
		self::assertSame(7, $row['created_by']);
		self::assertSame(7, $row['updated_by']);
		self::assertEquals($created, $row['created_at']);
		self::assertEquals($created, $row['updated_at']);

		$this->clock->time = $created->modify('+1 hour');
		$this->repository->update('notes', 1, ['title' => 'Edited', 'updated_by' => 99]);
		$row = $this->repository->get('notes', 1);
		self::assertNotNull($row);
		self::assertSame(7, $row['created_by']);
		self::assertNull($row['updated_by']);
		self::assertEquals($created, $row['created_at']);
		self::assertEquals($this->clock->now(), $row['updated_at']);

		$this->assertDenied(fn () => $this->repository->update('notes', 1, ['created_by' => 10]), guest: true);
		$this->assertDenied(fn () => $this->repository->update('notes', 1, ['created_at' => $this->clock->now()]), guest: true);

		$this->repository->create('notes', ['title' => 'Guest']);
		$guestNote = $this->repository->get('notes', 2);
		self::assertNotNull($guestNote);
		self::assertArrayHasKey('created_by', $guestNote);
		self::assertNull($guestNote['created_by']);
	}

	public function testTenantScopesRelatedReadsAndRejectsForgedAndCrossTenantWrites(): void
	{
		$r = $this->repository;
		$r->create('posts', ['title' => 'Root', 'comments' => [['title' => 'Reply']]], $this->admin);
		$this->assertDenied(fn () => $r->create('comments', ['post_id' => 1, 'title' => 'Other'], $this->other));

		$r->create('posts', ['title' => 'Root', 'comments' => [['title' => 'Other']]], $this->other);
		self::assertSame('root', $r->get('posts', 2, user: $this->other)['slug']);
		$this->assertDenied(fn () => $r->update('comments', 2, ['post_id' => 1], $this->other));

		// Simulate an inconsistent legacy link and check both traversal directions.
		$this->pdo->exec('UPDATE comments SET post_id = 1 WHERE id = 2');
		self::assertSame(
			[['comments' => [['title' => 'Reply', 'tenant_id' => 1]]]],
			$r->list('posts', ['comments' => ['title', 'tenant_id']], $this->admin),
		);
		self::assertSame([['post' => null]], $r->list('comments', ['post' => ['title']], $this->other));
		self::assertNull($r->get('posts', 1, user: $this->other));

		$this->assertDenied(fn () => $r->list('posts'), guest: true);
		$this->assertDenied(fn () => $r->create('posts', ['title' => 'X']), guest: true);
		$this->assertDenied(fn () => $r->update('posts', 1, ['title' => 'X'], $this->other));
		$this->assertDenied(fn () => $r->delete('posts', 1, $this->other));
		$this->assertDenied(fn () => $r->update('posts', 1, ['tenant_id' => 2], $this->admin));
		$this->assertDenied(fn () => $r->create('posts', ['title' => 'X', 'tenant_id' => 2], $this->admin));
		$this->assertDenied(fn () => $r->create('posts', [
			'title' => 'X',
			'comments' => [['title' => 'Y', 'tenant_id' => 2]],
		], $this->admin));
		self::assertSame([['title' => 'Root']], $r->list('posts', ['title'], $this->admin));
	}

	public function testTrashPermissionsAndRowGuardsAreIndependentOfNormalCrud(): void
	{
		$r = $this->repository;
		$editor = new BuiltinTestUser(8, 1);
		$r->create('posts', ['title' => 'Root'], $this->admin);

		$this->assertDenied(fn () => SoftDeletes::forceDelete($r, 'posts', 1, $this->admin));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($r, 'plain', 1, $this->admin));
		$this->assertDenied(fn () => $r->update('posts', 1, ['deleted_at' => $this->clock->now()], $editor));

		$write = $r->delete('posts', 1, $editor)->getExecutedWrites()[0];
		self::assertSame(RowEffectOperation::Update, $write->operation);
		self::assertTrue($write->removesRecord);
		self::assertCount(2, $write->command->getConditions());
		self::assertEquals($this->clock->now(), $write->values['deleted_at']);
		self::assertSame(8, $write->values['updated_by']);
		self::assertSame([], $r->list('posts', user: $this->admin));

		$this->assertDenied(fn () => $r->update('posts', 1, ['deleted_at' => null], $editor));
		$this->assertDenied(fn () => SoftDeletes::trashed($r, 'posts', user: $editor));
		$this->assertDenied(fn () => SoftDeletes::restore($r, 'posts', 1, $editor));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($r, 'posts', 1, $editor));
		self::assertSame([], SoftDeletes::trashed($r, 'posts', user: $this->other));
		$this->assertDenied(fn () => SoftDeletes::restore($r, 'posts', 1, $this->other));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($r, 'posts', 1, $this->other));

		self::assertSame([['id' => 1]], SoftDeletes::trashed($r, 'posts', ['id'], $this->admin));
		$restore = SoftDeletes::restore($r, 'posts', 1, $this->admin);
		self::assertCount(2, $restore->getExecutedWrites()[0]->command->getConditions());
		self::assertSame(['deleted_at' => null], $r->get('posts', 1, ['deleted_at'], $editor));

		$r->delete('posts', 1, $editor);
		$force = SoftDeletes::forceDelete($r, 'posts', 1, $this->admin);
		self::assertSame(RowEffectOperation::Delete, $force->getExecutedWrites()[0]->operation);
		self::assertCount(2, $force->getExecutedWrites()[0]->command->getConditions());
		self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn());
		self::assertSame(
			['insert', 'delete', 'Restore', 'delete', 'ForceDelete'],
			$this->pdo->query('SELECT action FROM audit_logs ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
		);
	}

	public function testEachTrashPermissionCoversOnlyItsOwnOperation(): void
	{
		$r = $this->repository;
		$viewer = new BuiltinTestUser(9, 1, permission: SoftDeletePermission::ViewTrashed);
		$restorer = new BuiltinTestUser(10, 1, permission: SoftDeletePermission::Restore);
		$purger = new BuiltinTestUser(11, 1, permission: SoftDeletePermission::ForceDelete);

		foreach (['Visible', 'Protected'] as $title) {
			$r->create('posts', ['title' => $title], $this->admin);
		}
		$this->assertDenied(fn () => $r->delete('posts', 1, $purger));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($r, 'posts', 1, $purger));
		$r->delete('posts', 1, $this->admin);
		$r->delete('posts', 2, $this->admin);

		$this->assertDenied(fn () => $r->list('posts', user: $viewer));
		self::assertSame([['title' => 'Visible']], SoftDeletes::trashed($r, 'posts', user: $viewer));
		$this->assertDenied(fn () => SoftDeletes::trashed($r, 'posts', ['tenant_id'], $viewer));
		$this->assertDenied(fn () => SoftDeletes::restore($r, 'posts', 1, $viewer));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($r, 'posts', 1, $restorer));
		$this->assertDenied(fn () => SoftDeletes::restore($r, 'posts', 2, $restorer));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($r, 'posts', 2, $purger));

		SoftDeletes::restore($r, 'posts', 1, $restorer);
		$this->assertDenied(fn () => $r->update('posts', 1, ['title' => 'Edited'], $restorer));
		self::assertSame(
			['title' => 'Visible', 'updated_by' => 10, 'deleted_at' => null],
			$r->get('posts', 1, ['title', 'updated_by', 'deleted_at'], $this->admin),
		);

		$r->delete('posts', 1, $this->admin);
		SoftDeletes::forceDelete($r, 'posts', 1, $purger);
		self::assertSame([['title' => 'Protected']], SoftDeletes::trashed($r, 'posts', ['title'], $this->admin));
	}

	public function testUnansweredPermissionCannotFallBackToAnAllowedCrudMethod(): void
	{
		$definitions = $this->buildDefinitions();
		$definitions->collection('posts')->policy(BuiltinCrudOnlyPolicy::class);
		$registry = $definitions->build($this->services);
		$r = RepositoryManager::fromRuntime($registry, $this->runtime, $this->services);

		$r->create('posts', ['title' => 'Original'], $this->admin);
		$r->update('posts', 1, ['title' => 'Edited'], $this->admin);
		self::assertSame([['title' => 'Edited']], $r->list('posts', ['title'], $this->admin));
		$r->delete('posts', 1, $this->admin);
		$this->assertDenied(fn () => SoftDeletes::trashed($r, 'posts', user: $this->admin));
		$this->assertDenied(fn () => SoftDeletes::restore($r, 'posts', 1, $this->admin));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($r, 'posts', 1, $this->admin));
	}

	public function testBehaviorActionsRejectUnrelatedKeysAndWritePayloads(): void
	{
		foreach ([
			[SoftDeletePermission::ViewTrashed, 1, null],
			[SoftDeletePermission::Restore, null, null],
			[SoftDeletePermission::Restore, 1, ['title' => 'Edited']],
			[SoftDeletePermission::ForceDelete, 1, ['title']],
		] as [$action, $key, $fields]) {
			try {
				$this->repository->perform('posts', $action, $this->admin, $key, $fields);
				self::fail('Expected invalid behavior action arguments.');
			} catch (InvalidArgumentException $error) {
				self::assertStringContainsString($action->name, $error->getMessage());
			}
		}
	}

	public function testTrashViewRequiresExplicitCoverageForRestrictedRelations(): void
	{
		$r = $this->repository;
		$r->create('posts', ['title' => 'Post', 'comments' => [['title' => 'Reply']]], $this->admin);
		$r->delete('posts', 1, $this->admin);

		$viewer = new BuiltinTestUser(9, 1, permission: SoftDeletePermission::ViewTrashed);
		$fields = ['comments' => ['title']];
		$this->assertDenied(fn () => SoftDeletes::trashed($r, 'posts', $fields, $viewer));

		$viewer->includeComments = true;
		self::assertSame([['comments' => [['title' => 'Reply']]]], SoftDeletes::trashed($r, 'posts', $fields, $viewer));
		$this->assertDenied(fn () => SoftDeletes::trashed($r, 'posts', ['comments' => ['tenant_id']], $viewer));
		$this->assertDenied(fn () => $r->list('comments', ['title'], $viewer));
	}

	public function testPerformViewTrashedWithSelfRelationAppliesOrdinaryScopeToNestedParent(): void
	{
		$this->repository->create('posts', ['title' => 'Live Parent'], $this->admin);
		$this->repository->create('posts', ['title' => 'Trashed Parent'], $this->admin);
		$this->repository->create('posts', ['title' => 'Child Of Live', 'parent_id' => 1], $this->admin);
		$this->repository->create('posts', ['title' => 'Child Of Trashed', 'parent_id' => 2], $this->admin);

		$this->repository->delete('posts', 2, $this->admin);
		$this->repository->delete('posts', 3, $this->admin);
		$this->repository->delete('posts', 4, $this->admin);

		$trashed = $this->repository->perform(
			'posts',
			SoftDeletePermission::ViewTrashed,
			$this->admin,
			fields: ['id', 'title', 'parent' => ['id', 'title']],
		);
		self::assertIsArray($trashed);

		$byTitle = array_column($trashed, null, 'title');
		self::assertArrayNotHasKey('Live Parent', $byTitle);
		self::assertSame(['id' => 1, 'title' => 'Live Parent'], $byTitle['Child Of Live']['parent']);
		self::assertNull($byTitle['Child Of Trashed']['parent']);
	}

	public function testSlugsHandleStoredPendingAndSelfCollisionsAndPartialChanges(): void
	{
		$r = $this->repository;
		$r->create('posts', ['title' => 'Olá, Mundo!', 'comments' => [['title' => 'Hi'], ['title' => 'Hi']]], $this->admin);
		self::assertSame(['hi', 'hi-2'], array_column($r->list('comments', ['slug'], $this->admin), 'slug'));

		$r->create('posts', ['title' => 'Ola Mundo'], $this->admin);
		$r->update('posts', 2, ['title' => 'OLA MUNDO'], $this->admin);
		self::assertSame(['ola-mundo', 'ola-mundo-2'], array_column($r->list('posts', ['slug'], $this->admin), 'slug'));

		$r->delete('posts', 1, $this->admin);
		$r->create('posts', ['title' => 'ola mundo'], $this->admin);
		self::assertSame('ola-mundo-3', $r->get('posts', 3, user: $this->admin)['slug']);

		$r->create('notes', ['title' => 'News', 'section' => 'Tech']);
		$r->update('notes', 1, ['title' => 'New version']);
		self::assertSame('tech-new-version', $r->get('notes', 1)['path']);
		$this->assertDenied(fn () => $r->update('notes', 1, ['path' => 'forged']), guest: true);
	}

	public function testStrictLogsShareFlushAndResolveGeneratedIdsWhileOptionalLogsFollowCommit(): void
	{
		$transactions = [];
		$this->pdo->sqliteCreateFunction('capture_transaction', function ($collection) use (&$transactions): void {
			$transactions[(string) $collection] = $this->pdo->inTransaction();
		});
		$this->pdo->exec(
			'CREATE TRIGGER audit_insert BEFORE INSERT ON audit_logs '
			. 'BEGIN SELECT capture_transaction(NEW.collection); END'
		);

		$result = $this->repository->create('posts', [
			'title' => 'Post',
			'comments' => [['title' => 'Reply']],
		], $this->admin);

		self::assertCount(3, $result->getExecutedWrites());
		self::assertSame(['posts' => true, 'comments' => false], $transactions);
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

		$this->repository->update('posts', 1, ['title' => 'Revision'], $this->admin);
		self::assertSame('update', $this->pdo->query('SELECT action FROM audit_logs WHERE id = 3')->fetchColumn());
	}

	public function testAuditFailureAbortsStrictGraphButNotBestEffortWrite(): void
	{
		$this->pdo->exec('DROP TABLE audit_logs');

		try {
			$this->repository->create('posts', ['title' => 'Root', 'comments' => [['title' => 'Reply']]], $this->admin);
			self::fail('Expected strict audit failure.');
		} catch (Throwable $error) {
			self::assertStringContainsString('audit_logs', $error->getMessage());
		}

		self::assertFalse($this->pdo->inTransaction());
		self::assertSame([], $this->repository->list('posts', user: $this->admin));
		self::assertSame([], $this->repository->list('comments', user: $this->admin));

		$this->repository->create('notes', ['title' => 'Still committed']);
		self::assertSame('Still committed', $this->repository->get('notes', 1)['title']);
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

		try {
			$this->repository->create('posts', ['title' => 'Root', 'comments' => [['title' => '']]], $this->admin);
			self::fail('Expected invalid child.');
		} catch (BuiltinValidationException $error) {
			self::assertStringContainsString('title', $error->getMessage());
		}

		self::assertSame(['posts'], $attempts);
		foreach (['posts', 'comments', 'audit_logs'] as $table) {
			self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn());
		}
	}

	public function testWithoutAuthorizationEnforcesAllBuiltInBehaviorsAndValidation(): void
	{
		$trusted = $this->repository->withoutAuthorization();
		$created = $this->clock->now();
		$bob = new BuiltinTestUser(8, 1);

		// Scope planner keeps behavior scopes and omits policy.* when includePolicies is false.
		$posts = $this->registry->getCollection('posts');
		self::assertNotNull($posts);
		$viewer = new BuiltinTestUser(9, 1, permission: SoftDeletePermission::ViewTrashed);
		$withPolicies = $this->repository->getScopePlanner()->plan(ScopeSet::empty(), [$posts], $viewer);
		$withoutPolicies = $this->repository->getScopePlanner()->plan(ScopeSet::empty(), [$posts], $viewer, includePolicies: false);
		self::assertSame(['scope.tenant', 'scope.live', 'policy.unprotected'], array_column($withPolicies->getScopes()->forCollection($posts), 'name'));
		self::assertSame(['scope.tenant', 'scope.live'], array_column($withoutPolicies->getScopes()->forCollection($posts), 'name'));

		// TenantScoped: missing tenant denied, cross-tenant isolated, forged tenant_id and cross-tenant FK rejected.
		$this->assertDenied(fn () => $trusted->list('posts'), guest: true);
		$this->assertDenied(fn () => $trusted->create('posts', ['title' => 'No tenant']), guest: true);

		$trusted->create('posts', [
			'title' => 'Olá Mundo',
			'comments' => [['title' => 'First']],
		], $this->admin);
		$trusted->create('posts', ['title' => 'Ola Mundo'], $bob);
		$trusted->create('posts', ['title' => 'Ola Mundo'], $this->other);

		// Slug collisions grouped by tenant_id + forged slug rejected.
		self::assertSame(['ola-mundo', 'ola-mundo-2'], array_column($trusted->list('posts', ['slug'], $this->admin), 'slug'));
		self::assertSame('ola-mundo', $trusted->get('posts', 3, ['slug'], $this->other)['slug']);
		$this->assertDenied(fn () => $trusted->create('posts', ['title' => 'Bad', 'slug' => 'forged'], $this->admin));
		$this->assertDenied(fn () => $trusted->update('posts', 1, ['slug' => 'forged'], $this->admin));

		// Cross-tenant read/update/delete, forged tenant_id, and cross-tenant FK rejected even under withoutAuthorization().
		self::assertNull($trusted->get('posts', 1, ['id'], $this->other));
		$this->assertDenied(fn () => $trusted->update('posts', 1, ['title' => 'Hacked'], $this->other));
		$this->assertDenied(fn () => $trusted->delete('posts', 1, $this->other));
		$this->assertDenied(fn () => $trusted->create('posts', ['title' => 'Forge', 'tenant_id' => 2], $this->admin));
		$this->assertDenied(fn () => $trusted->update('posts', 1, ['tenant_id' => 2], $this->admin));
		$this->assertDenied(fn () => $trusted->create('posts', [
			'title' => 'Forge Child',
			'comments' => [['title' => 'Child', 'tenant_id' => 2]],
		], $this->admin));
		$this->assertDenied(fn () => $trusted->create('comments', ['post_id' => 1, 'title' => 'Cross FK'], $this->other));
		$trusted->create('comments', ['post_id' => 3, 'title' => 'Tenant 2 comment'], $this->other);
		$this->assertDenied(fn () => $trusted->update('comments', 2, ['post_id' => 1], $this->other));

		// SoftDeletes: direct deleted_at writes rejected; ordinary delete soft-deletes; trash permissions still scope tenant & trashed.
		$this->assertDenied(fn () => $trusted->create('posts', ['title' => 'Pre-deleted', 'deleted_at' => $created], $this->admin));
		$this->assertDenied(fn () => $trusted->update('posts', 1, ['deleted_at' => $created], $this->admin));
		$deleteWrite = $trusted->delete('posts', 2, $bob)->getExecutedWrites()[0];
		self::assertSame(RowEffectOperation::Update, $deleteWrite->operation);
		self::assertTrue($deleteWrite->removesRecord);
		self::assertNull($trusted->get('posts', 2, ['id'], $bob));
		$this->assertDenied(fn () => $trusted->update('posts', 2, ['title' => 'Dead'], $bob));
		self::assertSame([], SoftDeletes::trashed($trusted, 'posts', ['id'], $this->other));
		$this->assertDenied(fn () => SoftDeletes::restore($trusted, 'posts', 2, $this->other));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($trusted, 'posts', 2, $this->other));

		// Restore and forceDelete succeed under withoutAuthorization() for same-tenant trashed row (even for user without trash policy permission).
		SoftDeletes::restore($trusted, 'posts', 2, $bob);
		self::assertSame('Ola Mundo', $trusted->get('posts', 2, ['title'], $bob)['title']);
		$this->assertDenied(fn () => SoftDeletes::restore($trusted, 'posts', 2, $bob));
		$trusted->delete('posts', 2, $bob);
		$force = SoftDeletes::forceDelete($trusted, 'posts', 2, $bob);
		self::assertSame(RowEffectOperation::Delete, $force->getExecutedWrites()[0]->operation);

		// Timestamps & Blameable remain enforced under withoutAuthorization().
		$trusted->create('notes', [
			'title' => 'Note 1',
			'created_by' => 999,
			'updated_by' => 999,
			'created_at' => $created->modify('-1 day'),
		], $this->admin);
		$note = $trusted->get('notes', 1);
		self::assertSame(7, $note['created_by']);
		self::assertEquals($created, $note['created_at']);

		$this->clock->time = $created->modify('+1 hour');
		$trusted->update('notes', 1, ['title' => 'Edited']);
		$note = $trusted->get('notes', 1);
		self::assertSame(7, $note['created_by']);
		self::assertNull($note['updated_by']);
		self::assertEquals($this->clock->now(), $note['updated_at']);
		$this->assertDenied(fn () => $trusted->update('notes', 1, ['created_by' => 1]), guest: true);
		$this->assertDenied(fn () => $trusted->update('notes', 1, ['created_at' => $this->clock->now()]), guest: true);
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

		$runtime = (new SqlRuntimeFactory())->create($pdo);
		$services = BuiltinBehaviors::resolver(runtime: $runtime, clock: $this->clock);
		$defs = new Definitions();
		$defs->collection('memberships')
			->policy(AllowAllPolicy::class)
			->use(Auditable::class, ['failSilently' => false])
			->primaryKey('org_id', 'user_id')
			->field('org_id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('role', 'string')->end();

		$registry = $defs->build($services);
		$repo = RepositoryManager::fromRuntime($registry, $runtime, $services);
		$repo->create('memberships', ['org_id' => 10, 'user_id' => 20, 'role' => 'admin'], $this->admin);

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
		$repoAuto = RepositoryManager::fromRuntime($regAuto, $runtime, $services);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('composite keys');
		$repoAuto->create('composite_auto', ['tenant_id' => 1, 'name' => 'A'], $this->admin);
	}

	public function testStrictAuditAppendIsNonRecursiveEvenWithRegistryBehavior(): void
	{
		$spy = new BuiltinTransformSpyRegistryBehavior();
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');
		$pdo->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, collection TEXT NOT NULL, record_id TEXT NULL, action TEXT NOT NULL, actor_id TEXT NULL, created_at TEXT NOT NULL)');

		$runtime = (new SqlRuntimeFactory())->create($pdo);
		$services = BuiltinBehaviors::resolver(
			runtime: $runtime,
			clock: $this->clock,
			services: [BuiltinTransformSpyRegistryBehavior::class => $spy],
		);

		$defs = new Definitions();
		$defs->use(BuiltinTransformSpyRegistryBehavior::class);
		$defs->collection('items')
			->policy(AllowAllPolicy::class)
			->use(Auditable::class, ['failSilently' => false])
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();

		$registry = $defs->build($services);
		$repo = RepositoryManager::fromRuntime($registry, $runtime, $services);

		$result = $repo->create('items', ['title' => 'First'], $this->admin);
		self::assertCount(2, $result->getExecutedWrites());
		self::assertSame(['items'], $spy->transformedCollections);
		self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn());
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

	/** @var list<string> */
	public array $committed = [];

	public ?OperationContext $context = null;

	public function define(Collection $collection, array $options): void
	{
		$this->calls++;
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

	public function afterCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
		if (isset($write->values['title']) && is_string($write->values['title'])) {
			$this->committed[] = $write->values['title'];
		}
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

final class BuiltinTitleRequiredValidator implements WriteValidatorInterface
{
	public function validateDraft(FlushDraft $draft): void
	{
	}

	public function validateFlushResult(FlushResult $result): void
	{
		foreach ($result->getExecutedWrites() as $write) {
			if (array_key_exists('title', $write->values) && trim((string) $write->values['title']) === '') {
				throw new BuiltinValidationException('Field title is required.');
			}
		}
	}
}

final class BuiltinTransformSpyRegistryBehavior extends RegistryBehavior
{
	/** @var list<string> */
	public array $transformedCollections = [];

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$this->transformedCollections[] = $draft->get($id)->collection->getName();
	}
}
