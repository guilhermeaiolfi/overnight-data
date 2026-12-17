<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use Closure;
use LogicException;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BuiltinBehaviors;
use ON\Data\Behavior\Slug;
use ON\Data\Behavior\TenantResolverInterface;
use ON\Data\Behavior\TenantScoped;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\MetadataTrait;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Definition\Relation\ForeignKeySpec;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Session;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Relation\Loader\BelongsToLoader;
use ON\Data\Repository\RepositoryManager;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Support\DefinitionNode;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Exhaustive SQLite tests for relation-owned ForeignKeySpec validation in {@see TenantScoped}:
 * source vs inverse ownership, self-relations, composite keys (with and without tenant_id),
 * custom RelationInterface implementations, ValueRef nested writes and updates,
 * M2M junction collections, and withoutAuthorization() enforcement.
 */
final class TenantScopedTest extends TestCase
{
	private object $t1;
	private object $t2;

	protected function setUp(): void
	{
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite driver is required.');
		}

		$this->t1 = (object) ['id' => 1, 'tenant' => 1];
		$this->t2 = (object) ['id' => 2, 'tenant' => 2];
	}

	public function testInverseOnlyHasManyAndHasOnePreventCrossTenantReferencesWithoutBelongsTo(): void
	{
		$pdo = $this->createPdo([
			'CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, tenant_id INTEGER NOT NULL)',
			'CREATE TABLE comments (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NULL, title TEXT NOT NULL, tenant_id INTEGER NOT NULL)',
			'CREATE TABLE details (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, body TEXT NOT NULL, tenant_id INTEGER NOT NULL)',
		]);

		// Note: comments and details declare NO belongsTo() — only posts declares hasMany/hasOne!
		$defs = new Definitions();
		$defs->collection('posts')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->hasMany('comments', 'comments')->innerKey('id')->outerKey('post_id')->foreignKey(false)->end()
			->hasOne('detail', 'details')->innerKey('id')->outerKey('post_id')->foreignKey(false)->end();

		$defs->collection('comments')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('post_id', 'int')->nullable(true)->end()
			->field('title', 'string')->end();

		$defs->collection('details')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('post_id', 'int')->end()
			->field('body', 'string')->end();

		$defs->use(TenantScoped::class);

		$repo = $this->buildRepository($pdo, $defs);
		$trusted = $repo->withoutAuthorization();

		$repo->create('posts', [
			'title' => 'T1 Post',
			'comments' => [['title' => 'T1 Comment']],
			'detail' => ['body' => 'T1 Detail'],
		], $this->t1);

		$repo->create('posts', ['title' => 'T2 Post'], $this->t2);

		// Cross-tenant direct creates on inverse-owned child collections MUST fail in both normal and trusted mode.
		$this->assertDenied(fn () => $repo->create('comments', ['post_id' => 1, 'title' => 'Cross'], $this->t2));
		$this->assertDenied(fn () => $trusted->create('comments', ['post_id' => 1, 'title' => 'Cross'], $this->t2));
		$this->assertDenied(fn () => $repo->create('details', ['post_id' => 1, 'body' => 'Cross'], $this->t2));
		$this->assertDenied(fn () => $trusted->create('details', ['post_id' => 1, 'body' => 'Cross'], $this->t2));

		// Same-tenant direct creates and nullable unlinked creates succeed.
		$repo->create('comments', ['post_id' => 2, 'title' => 'T2 Comment'], $this->t2);
		$repo->create('comments', ['post_id' => null, 'title' => 'Orphan'], $this->t2);
		$repo->create('details', ['post_id' => 2, 'body' => 'T2 Detail'], $this->t2);

		// Cross-tenant updates on inverse-owned child collections MUST fail (including under withoutAuthorization()).
		$this->assertDenied(fn () => $repo->update('comments', 2, ['post_id' => 1], $this->t2));
		$this->assertDenied(fn () => $trusted->update('comments', 2, ['post_id' => 1], $this->t2));
		$this->assertDenied(fn () => $trusted->update('details', 2, ['post_id' => 1], $this->t2));

		// Unlinking a nullable FK on update succeeds.
		$repo->update('comments', 2, ['post_id' => null], $this->t2);
		self::assertNull($repo->get('comments', 2, ['post_id'], $this->t2)['post_id']);

		// Existing-owner nested create via update() uses a ValueRef to the existing parent record.
		$repo->update('posts', 2, ['comments' => [['title' => 'Nested on existing T2']]], $this->t2);
		self::assertCount(3, $repo->list('comments', ['id'], $this->t2));
	}

	public function testSelfRelationDistinguishesSourceFromInverseOwnership(): void
	{
		$pdo = $this->createPdo([
			'CREATE TABLE nodes (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_id INTEGER NULL, title TEXT NOT NULL, tenant_id INTEGER NOT NULL)',
		]);

		// Only declare inverse hasMany('children', 'nodes') — NO belongsTo on nodes!
		$defs = new Definitions();
		$defs->collection('nodes')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('parent_id', 'int')->nullable(true)->end()
			->field('title', 'string')->end()
			->hasMany('children', 'nodes')->innerKey('id')->outerKey('parent_id')->foreignKey(false)->end();

		$defs->use(TenantScoped::class);

		$repo = $this->buildRepository($pdo, $defs);
		$trusted = $repo->withoutAuthorization();

		// Root node with no parent_id succeeds (id is referencedField, NOT owningField!).
		$repo->create('nodes', [
			'title' => 'T1 Root',
			'children' => [['title' => 'T1 Nested Child']],
		], $this->t1);

		$repo->create('nodes', ['title' => 'T2 Root'], $this->t2);

		// Cross-tenant parent_id on create and update is rejected in both modes.
		$this->assertDenied(fn () => $repo->create('nodes', ['title' => 'Bad Child', 'parent_id' => 1], $this->t2));
		$this->assertDenied(fn () => $trusted->create('nodes', ['title' => 'Bad Child', 'parent_id' => 1], $this->t2));
		$this->assertDenied(fn () => $repo->update('nodes', 3, ['parent_id' => 1], $this->t2));
		$this->assertDenied(fn () => $trusted->update('nodes', 3, ['parent_id' => 1], $this->t2));

		// Same-tenant parent_id and clearing parent_id to null succeed.
		$repo->create('nodes', ['title' => 'T2 Child', 'parent_id' => 3], $this->t2);
		$repo->update('nodes', 4, ['parent_id' => null], $this->t2);
		self::assertNull($repo->get('nodes', 4, ['parent_id'], $this->t2)['parent_id']);
	}

	public function testCompositeKeysIncludingTenantIdCoverNestedValueRefAndSlug(): void
	{
		$pdo = $this->createPdo([
			'CREATE TABLE projects (tenant_id INTEGER NOT NULL, code TEXT NOT NULL, title TEXT NOT NULL, slug TEXT NOT NULL, PRIMARY KEY (tenant_id, code), UNIQUE (tenant_id, slug))',
			'CREATE TABLE tasks (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, project_code TEXT NULL, title TEXT NOT NULL, slug TEXT NOT NULL, UNIQUE (tenant_id, slug))',
		]);

		$defs = new Definitions();
		$defs->collection('projects')
			->policy(AllowAllPolicy::class)
			->primaryKey('tenant_id', 'code')
			->field('tenant_id', 'int')->end()
			->field('code', 'string')->end()
			->field('title', 'string')->end()
			->hasMany('tasks', 'tasks')->innerKey(['tenant_id', 'code'])->outerKey(['tenant_id', 'project_code'])->foreignKey(false)->end();

		$defs->collection('tasks')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->end()
			->field('project_code', 'string')->nullable(true)->end()
			->field('title', 'string')->end()
			->belongsTo('project', 'projects')->innerKey(['tenant_id', 'project_code'])->outerKey(['tenant_id', 'code'])->foreignKey(false)->end();

		$defs->use(TenantScoped::class);
		$defs->use(Slug::class, ['uniqueBy' => 'tenant_id']);

		$repo = $this->buildRepository($pdo, $defs);
		$trusted = $repo->withoutAuthorization();

		// Nested create with composite key ['tenant_id', 'code'] generates ValueRefs for BOTH tenant_id and project_code!
		$repo->create('projects', [
			'code' => 'ALPHA',
			'title' => 'Alpha Project',
			'tasks' => [
				['title' => 'Build'],
				['title' => 'Build'],
			],
		], $this->t1);

		self::assertSame(['build', 'build-2'], array_column($repo->list('tasks', ['slug'], $this->t1), 'slug'));

		// Standalone nullable task without project_code succeeds even though tenant_id is stamped.
		$repo->create('tasks', ['title' => 'Unassigned'], $this->t1);
		self::assertNull($repo->get('tasks', 3, ['project_code'], $this->t1)['project_code']);

		// Tenant 2 cannot reference Tenant 1's ALPHA project code!
		$this->assertDenied(fn () => $repo->create('tasks', ['project_code' => 'ALPHA', 'title' => 'Stolen'], $this->t2));
		$this->assertDenied(fn () => $trusted->create('tasks', ['project_code' => 'ALPHA', 'title' => 'Stolen'], $this->t2));

		// Tenant 2 CAN create its own ALPHA project and tasks referencing it!
		$repo->create('projects', ['code' => 'ALPHA', 'title' => 'T2 Alpha'], $this->t2);
		$repo->create('tasks', ['project_code' => 'ALPHA', 'title' => 'T2 Task'], $this->t2);

		// Tenant 2 cannot reference a non-existent code in tenant 2 or forge tenant_id in nested child.
		$this->assertDenied(fn () => $repo->create('tasks', ['project_code' => 'NOPE', 'title' => 'Bad'], $this->t2));

		// Forging tenant_id on a nested child whose composite relation also writes tenant_id is rejected before execution.
		try {
			$trusted->create('projects', [
				'code' => 'BETA',
				'title' => 'Beta',
				'tasks' => [['title' => 'Forged', 'tenant_id' => 1]],
			], $this->t2);
			self::fail('Expected forged nested tenant_id to fail.');
		} catch (StateException|AccessDeniedException) {
			$this->addToAssertionCount(1);
		}
		// Forging tenant_id on a standalone create/update with composite FK is rejected with AccessDeniedException.
		$this->assertDenied(fn () => $trusted->create('tasks', ['project_code' => 'ALPHA', 'title' => 'Forged', 'tenant_id' => 1], $this->t2));

		// Update on existing composite-key owner with nested create validates ValueRef against existing parent.
		$repo->update('projects', ['tenant_id' => 2, 'code' => 'ALPHA'], [
			'tasks' => [['title' => 'Nested on existing composite owner']],
		], $this->t2);
		self::assertCount(2, $repo->list('tasks', ['id'], $this->t2));
	}

	public function testCompositeKeysWithoutTenantIdValidatePartialUpdates(): void
	{
		$pdo = $this->createPdo([
			'CREATE TABLE regions (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, region_code TEXT NOT NULL, item_code TEXT NOT NULL, title TEXT NOT NULL)',
			'CREATE TABLE links (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, region_code TEXT NOT NULL, item_code TEXT NULL, label TEXT NOT NULL)',
		]);

		$defs = new Definitions();
		$defs->collection('regions')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('region_code', 'string')->end()
			->field('item_code', 'string')->end()
			->field('title', 'string')->end();

		$defs->collection('links')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('region_code', 'string')->end()
			->field('item_code', 'string')->nullable(true)->end()
			->field('label', 'string')->end()
			->belongsTo('region', 'regions')
				->innerKey(['region_code', 'item_code'])
				->outerKey(['region_code', 'item_code'])
				->foreignKey(false)
				->end();

		$defs->use(TenantScoped::class);

		$repo = $this->buildRepository($pdo, $defs);
		$trusted = $repo->withoutAuthorization();

		$repo->create('regions', ['region_code' => 'us', 'item_code' => 'A1', 'title' => 'T1 US A1'], $this->t1);
		$repo->create('regions', ['region_code' => 'us', 'item_code' => 'A2', 'title' => 'T1 US A2'], $this->t1);
		$repo->create('regions', ['region_code' => 'eu', 'item_code' => 'A1', 'title' => 'T2 EU A1'], $this->t2);

		// Valid composite insert and nullable-item_code unlinked insert.
		$repo->create('links', ['region_code' => 'us', 'item_code' => 'A1', 'label' => 'Link 1'], $this->t1);
		$repo->create('links', ['region_code' => 'eu', 'label' => 'Unlinked EU'], $this->t1);

		// Cross-tenant composite insert denied.
		$this->assertDenied(fn () => $repo->create('links', ['region_code' => 'eu', 'item_code' => 'A1', 'label' => 'Cross'], $this->t1));
		$this->assertDenied(fn () => $trusted->create('links', ['region_code' => 'eu', 'item_code' => 'A1', 'label' => 'Cross'], $this->t1));

		// Partial update changing ONLY item_code to another valid item in same region_code succeeds!
		$repo->update('links', 1, ['item_code' => 'A2'], $this->t1);
		self::assertSame('A2', $repo->get('links', 1, ['item_code'], $this->t1)['item_code']);

		// Partial update changing ONLY region_code from 'us' to 'eu' (while existing item_code is 'A2' or 'A1') MUST fail!
		$repo->update('links', 1, ['item_code' => 'A1'], $this->t1);
		$this->assertDenied(fn () => $repo->update('links', 1, ['region_code' => 'eu'], $this->t1));
		$this->assertDenied(fn () => $trusted->update('links', 1, ['region_code' => 'eu'], $this->t1));

		// Partial update on unlinked row (item_code is null) changing region_code succeeds.
		$repo->update('links', 2, ['region_code' => 'ap'], $this->t1);
		self::assertSame('ap', $repo->get('links', 2, ['region_code'], $this->t1)['region_code']);
	}

	public function testCustomRelationImplementingForeignKeySpecsIsEnforcedWithoutInstanceof(): void
	{
		$pdo = $this->createPdo([
			'CREATE TABLE owners (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, tenant_id INTEGER NOT NULL)',
			'CREATE TABLE assets (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_ref INTEGER NOT NULL, name TEXT NOT NULL, tenant_id INTEGER NOT NULL)',
		]);

		$defs = new Definitions();
		$defs->collection('owners')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();

		$assets = $defs->collection('assets')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('owner_ref', 'int')->end()
			->field('name', 'string')->end();

		/** @var CustomSpecRelation $custom */
		$custom = $assets->relation('custom_owner', CustomSpecRelation::class);
		$custom->collection('owners')->innerKey('owner_ref')->outerKey('id');

		$defs->use(TenantScoped::class);

		$repo = $this->buildRepository($pdo, $defs);
		$trusted = $repo->withoutAuthorization();

		$repo->create('owners', ['name' => 'T1 Owner'], $this->t1);
		$repo->create('owners', ['name' => 'T2 Owner'], $this->t2);

		$repo->create('assets', ['owner_ref' => 1, 'name' => 'Valid'], $this->t1);
		$this->assertDenied(fn () => $repo->create('assets', ['owner_ref' => 1, 'name' => 'Cross'], $this->t2));
		$this->assertDenied(fn () => $trusted->create('assets', ['owner_ref' => 1, 'name' => 'Cross'], $this->t2));
		$this->assertDenied(fn () => $trusted->update('assets', 1, ['owner_ref' => 2], $this->t1));
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testForgedValueRefToExistingCrossTenantRecordIsRejected(bool $tenantFirst): void
	{
		$pdo = $this->createPdo([
			'CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, tenant_id INTEGER NOT NULL)',
			'CREATE TABLE comments (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, title TEXT NOT NULL, tenant_id INTEGER NOT NULL)',
		]);

		$defs = new Definitions();
		$defs->collection('posts')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();

		$defs->collection('comments')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('post_id', 'int')->end()
			->field('title', 'string')->end()
			->belongsTo('post', 'posts')->innerKey('post_id')->outerKey('id')->foreignKey(false)->end();

		if ($tenantFirst) {
			$defs->use(TenantScoped::class);
		}
		$defs->use(ForgedValueRefBehavior::class, only: ['comments']);
		if (! $tenantFirst) {
			$defs->use(TenantScoped::class);
		}

		$forger = new ForgedValueRefBehavior();
		$runtime = (new SqlRuntimeFactory())->create($pdo);
		$services = BuiltinBehaviors::resolver(
			runtime: $runtime,
			tenants: $this->tenantResolver(),
			services: [ForgedValueRefBehavior::class => $forger],
		);
		$registry = $defs->build($services);
		$repo = RepositoryManager::fromRuntime($registry, $runtime, $services);

		$repo->create('posts', ['title' => 'T1 Post'], $this->t1);
		$repo->create('posts', ['title' => 'T2 Post'], $this->t2);

		// Forging a ValueRef pointing to existing T1 Post (id=1) while acting as T2 MUST be rejected!
		$forger->forgedPostId = 1;
		$this->assertDenied(fn () => $repo->create('comments', ['post_id' => 2, 'title' => 'Sneaky'], $this->t2));
		$this->assertDenied(fn () => $repo->withoutAuthorization()->create('comments', ['post_id' => 2, 'title' => 'Sneaky'], $this->t2));

		// Pointing ValueRef to same-tenant existing Post (id=2) succeeds.
		$forger->forgedPostId = 2;
		$repo->create('comments', ['post_id' => 2, 'title' => 'Legit'], $this->t2);
		self::assertCount(1, $repo->list('comments', ['id'], $this->t2));
	}

	public function testTenantScopedM2MJunctionValidatesBothReferencedCollections(): void
	{
		$pdo = $this->createPdo([
			'CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, tenant_id INTEGER NOT NULL)',
			'CREATE TABLE tags (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, tenant_id INTEGER NOT NULL)',
			'CREATE TABLE post_tags (post_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, tenant_id INTEGER NOT NULL, PRIMARY KEY (post_id, tag_id))',
		]);

		$defs = new Definitions();
		$defs->collection('posts')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->manyToMany('tags', 'tags')
				->innerKey('id')->outerKey('id')
				->through('post_tags')->innerKey('post_id')->outerKey('tag_id')->end()
				->foreignKey(false)
				->end();

		$defs->collection('tags')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();

		$defs->collection('post_tags')
			->policy(AllowAllPolicy::class)
			->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end();

		$defs->use(TenantScoped::class);

		$repo = $this->buildRepository($pdo, $defs);
		$trusted = $repo->withoutAuthorization();

		$repo->create('posts', ['title' => 'T1 Post', 'tags' => [['name' => 'PHP']]], $this->t1);
		$repo->create('posts', ['title' => 'T2 Post'], $this->t2);
		$repo->create('tags', ['name' => 'T2 Tag'], $this->t2);

		// Valid same-tenant junction row succeeds.
		$repo->create('post_tags', ['post_id' => 2, 'tag_id' => 2], $this->t2);

		// Cross-tenant post_id or cross-tenant tag_id on junction row is rejected (no belongsTo declared on post_tags!).
		$this->assertDenied(fn () => $repo->create('post_tags', ['post_id' => 1, 'tag_id' => 2], $this->t2));
		$this->assertDenied(fn () => $trusted->create('post_tags', ['post_id' => 2, 'tag_id' => 1], $this->t2));
	}

	public function testStringTenantIdTypeWorksAcrossReadsAndWrites(): void
	{
		$pdo = $this->createPdo([
			'CREATE TABLE docs (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, tenant_id TEXT NOT NULL)',
		]);

		$defs = new Definitions();
		$defs->collection('docs')
			->policy(AllowAllPolicy::class)
			->use(TenantScoped::class, ['type' => 'string'])
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();

		$repo = $this->buildRepository($pdo, $defs);
		$acme = (object) ['id' => 1, 'tenant' => 'org-acme'];
		$globex = (object) ['id' => 2, 'tenant' => 'org-globex'];
		$empty = (object) ['id' => 3, 'tenant' => ''];

		$repo->create('docs', ['title' => 'Acme Doc'], $acme);
		self::assertSame([['title' => 'Acme Doc', 'tenant_id' => 'org-acme']], $repo->list('docs', ['title', 'tenant_id'], $acme));
		self::assertSame([], $repo->list('docs', ['title'], $globex));
		$this->assertDenied(fn () => $repo->list('docs', ['title'], $empty));
		$this->assertDenied(fn () => $repo->create('docs', ['title' => 'Forged', 'tenant_id' => 'org-globex'], $acme));
	}

	/**
	 * @param list<string> $statements
	 */
	private function createPdo(array $statements): PDO
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		foreach ($statements as $sql) {
			$pdo->exec($sql);
		}

		return $pdo;
	}

	private function buildRepository(PDO $pdo, Definitions $definitions): RepositoryManager
	{
		$runtime = (new SqlRuntimeFactory())->create($pdo);
		$services = BuiltinBehaviors::resolver(
			runtime: $runtime,
			tenants: $this->tenantResolver(),
		);
		$registry = $definitions->build($services);

		return RepositoryManager::fromRuntime($registry, $runtime, $services);
	}

	private function tenantResolver(): TenantResolverInterface
	{
		return new class () implements TenantResolverInterface {
			public function resolve(mixed $user): int|string|null
			{
				return is_object($user) && property_exists($user, 'tenant') ? $user->tenant : null;
			}
		};
	}

	private function assertDenied(Closure $call): void
	{
		try {
			$call();
			self::fail('Expected AccessDeniedException.');
		} catch (AccessDeniedException) {
			$this->addToAssertionCount(1);
		}
	}
}

/**
 * Custom RelationInterface implementation (does not extend any built-in concrete relation)
 * declaring its reference ownership via {@see ForeignKeySpec}.
 */
final class CustomSpecRelation extends DefinitionNode implements RelationInterface
{
	use MetadataTrait;

	public function getParent(): DefinitionInterface
	{
		$owner = $this->owner();

		return $owner instanceof DefinitionInterface
			? $owner
			: throw new LogicException('Invalid relation parent.');
	}

	public function collection(string $name): self
	{
		return $this->set('collectionName', $name);
	}

	public function getCollectionName(): string
	{
		return $this->getString('collectionName');
	}

	public function getCollection(): CollectionInterface
	{
		return $this->collectionLookup()->getCollection($this->getCollectionName())
			?? throw new LogicException('Unknown target collection.');
	}

	public function isNullable(): bool
	{
		return false;
	}

	public function isCascade(): bool
	{
		return false;
	}

	public function hasForeignKey(): bool
	{
		return false;
	}

	public function getOnDelete(): ForeignKeyAction
	{
		return ForeignKeyAction::NO_ACTION;
	}

	public function getExplicitOnDelete(): ?ForeignKeyAction
	{
		return null;
	}

	public function getOnUpdate(): ForeignKeyAction
	{
		return ForeignKeyAction::NO_ACTION;
	}

	public function getExplicitOnUpdate(): ?ForeignKeyAction
	{
		return null;
	}

	public function getForeignKeySpecs(): array
	{
		$parent = $this->getParent()->getName();

		return [
			new ForeignKeySpec(
				owningCollection: $parent,
				owningFields: $this->getInnerKeys(),
				referencedCollection: $this->getCollectionName(),
				referencedFields: $this->getOuterKeys(),
				sourceLabel: $parent . '.' . $this->getName(),
				enabled: false,
			),
		];
	}

	public function isExclusive(): bool
	{
		return false;
	}

	public function getLoadStrategy(): string
	{
		return 'lazy';
	}

	public function innerKey(string $field): self
	{
		return $this->set('inner_keys', [$field]);
	}

	public function getInnerKey(): string|array
	{
		return $this->getInnerKeys()[0];
	}

	public function getInnerKeys(): array
	{
		/** @var list<string> $keys */
		$keys = $this->getArray('inner_keys');

		return $keys;
	}

	public function getInnerField(): FieldInterface
	{
		return $this->getParent()->getFields()->get($this->getInnerKeys()[0]);
	}

	public function outerKey(string $field): self
	{
		return $this->set('outer_keys', [$field]);
	}

	public function getOuterKey(): string|array
	{
		return $this->getOuterKeys()[0];
	}

	public function getOuterKeys(): array
	{
		/** @var list<string> $keys */
		$keys = $this->getArray('outer_keys');

		return $keys;
	}

	public function getOuterField(): FieldInterface
	{
		return $this->getCollection()->getFields()->get($this->getOuterKeys()[0]);
	}

	public function getKeyPairing(): RelationKeyPairing
	{
		return RelationKeyPairing::from($this->getInnerKeys(), $this->getOuterKeys());
	}

	public function getLoader(): string
	{
		return BelongsToLoader::class;
	}

	public function getPersistencePlanner(): ?string
	{
		return null;
	}

	public function getWhere(): array
	{
		return [];
	}

	public function getOrderBy(): array
	{
		return [];
	}

	public function getCardinality(): RelationCardinality
	{
		return RelationCardinality::SINGLE;
	}

	public function isJunction(): bool
	{
		return false;
	}
}

/**
 * Test behavior that injects a ValueRef pointing to an existing identified post record
 * BEFORE TenantScoped::transform() runs, verifying TenantScoped rejects cross-tenant ValueRefs.
 */
final class ForgedValueRefBehavior extends Behavior
{
	public ?int $forgedPostId = null;

	private ?string $identifiedHash = null;

	public function beforeFlush(Session $session, OperationContext $context, array $registrations): void
	{
		$this->identifiedHash = null;
		if ($this->forgedPostId === null) {
			return;
		}

		$posts = $context->collection->getRegistry()->getCollection('posts');
		if ($posts === null) {
			return;
		}

		$schema = new RepresentationSchema($posts);
		$schema->addField(new RepresentationFieldSchema('id', $posts, 'id'));
		$stub = (object) ['id' => $this->forgedPostId];
		$session->identify($posts, $this->forgedPostId, $stub, $schema);
		$this->identifiedHash = $session->getRepresentations()->get($stub)?->getSingleRecord()?->getStateHash();
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		if ($this->identifiedHash === null) {
			return;
		}

		$effect = $draft->get($id);
		if ($effect->collection->getName() !== 'comments' || $effect->operation !== RowEffectOperation::Insert) {
			return;
		}

		$postSnapshot = $draft->getChangeSet()->getRecord($this->identifiedHash);
		if ($postSnapshot === null) {
			return;
		}

		$draft->replace($id, $effect->withValue('post_id', $postSnapshot->getValueRef('id')));
	}
}
