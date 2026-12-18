<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use Closure;
use LogicException;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BuiltinBehaviors;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\Behavior\Slug;
use ON\Data\Behavior\TenantResolverInterface;
use ON\Data\Behavior\TenantScoped;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\MetadataTrait;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Definition\Relation\ForeignKeySpec;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Key;
use ON\Data\Operation\OperationContext;
use ON\Data\Operation\WriteValidatorInterface;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Session;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Relation\Loader\BelongsToLoader;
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

		[$runtime, $registry] = $this->buildRuntime($pdo, $defs);
		$t1 = $runtime->forUser($this->t1);
		$t2 = $runtime->forUser($this->t2);
		$t2Trusted = $t2->withoutAuthorization();

		$this->create($t1, $registry, 'posts', [
			'title' => 'T1 Post',
			'comments' => [['title' => 'T1 Comment']],
			'detail' => ['body' => 'T1 Detail'],
		]);

		$this->create($t2, $registry, 'posts', ['title' => 'T2 Post']);

		// Cross-tenant direct creates on inverse-owned child collections MUST fail in both normal and trusted mode.
		$this->assertDenied(fn () => $this->create($t2, $registry, 'comments', ['post_id' => 1, 'title' => 'Cross']));
		$this->assertDenied(fn () => $this->create($t2Trusted, $registry, 'comments', ['post_id' => 1, 'title' => 'Cross']));
		$this->assertDenied(fn () => $this->create($t2, $registry, 'details', ['post_id' => 1, 'body' => 'Cross']));
		$this->assertDenied(fn () => $this->create($t2Trusted, $registry, 'details', ['post_id' => 1, 'body' => 'Cross']));

		// Same-tenant direct creates and nullable unlinked creates succeed.
		$this->create($t2, $registry, 'comments', ['post_id' => 2, 'title' => 'T2 Comment']);
		$this->create($t2, $registry, 'comments', ['post_id' => null, 'title' => 'Orphan']);
		$this->create($t2, $registry, 'details', ['post_id' => 2, 'body' => 'T2 Detail']);

		// Cross-tenant updates on inverse-owned child collections MUST fail (including under withoutAuthorization()).
		$this->assertDenied(fn () => $this->update($t2, $registry, 'comments', 2, ['post_id' => 1]));
		$this->assertDenied(fn () => $this->update($t2Trusted, $registry, 'comments', 2, ['post_id' => 1]));
		$this->assertDenied(fn () => $this->update($t2Trusted, $registry, 'details', 2, ['post_id' => 1]));

		// Unlinking a nullable FK on update succeeds.
		$this->update($t2, $registry, 'comments', 2, ['post_id' => null]);
		self::assertNull($this->get($t2, $registry, 'comments', 2, ['post_id'])['post_id']);

		// Existing-owner nested create via update() uses a ValueRef to the existing parent record.
		$this->update($t2, $registry, 'posts', 2, ['comments' => [['title' => 'Nested on existing T2']]]);
		self::assertCount(3, $this->list($t2, $registry, 'comments', ['id']));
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

		[$runtime, $registry] = $this->buildRuntime($pdo, $defs);
		$t1 = $runtime->forUser($this->t1);
		$t2 = $runtime->forUser($this->t2);
		$t2Trusted = $t2->withoutAuthorization();

		// Root node with no parent_id succeeds (id is referencedField, NOT owningField!).
		$this->create($t1, $registry, 'nodes', [
			'title' => 'T1 Root',
			'children' => [['title' => 'T1 Nested Child']],
		]);

		$this->create($t2, $registry, 'nodes', ['title' => 'T2 Root']);

		// Cross-tenant parent_id on create and update is rejected in both modes.
		$this->assertDenied(fn () => $this->create($t2, $registry, 'nodes', ['title' => 'Bad Child', 'parent_id' => 1]));
		$this->assertDenied(fn () => $this->create($t2Trusted, $registry, 'nodes', ['title' => 'Bad Child', 'parent_id' => 1]));
		$this->assertDenied(fn () => $this->update($t2, $registry, 'nodes', 3, ['parent_id' => 1]));
		$this->assertDenied(fn () => $this->update($t2Trusted, $registry, 'nodes', 3, ['parent_id' => 1]));

		// Same-tenant parent_id and clearing parent_id to null succeed.
		$this->create($t2, $registry, 'nodes', ['title' => 'T2 Child', 'parent_id' => 3]);
		$this->update($t2, $registry, 'nodes', 4, ['parent_id' => null]);
		self::assertNull($this->get($t2, $registry, 'nodes', 4, ['parent_id'])['parent_id']);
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

		[$runtime, $registry] = $this->buildRuntime($pdo, $defs);
		$t1 = $runtime->forUser($this->t1);
		$t2 = $runtime->forUser($this->t2);
		$t2Trusted = $t2->withoutAuthorization();

		// Nested create with composite key ['tenant_id', 'code'] generates ValueRefs for BOTH tenant_id and project_code!
		$this->create($t1, $registry, 'projects', [
			'code' => 'ALPHA',
			'title' => 'Alpha Project',
			'tasks' => [
				['title' => 'Build'],
				['title' => 'Build'],
			],
		]);

		self::assertSame(['build', 'build-2'], array_column($this->list($t1, $registry, 'tasks', ['slug']), 'slug'));

		// Standalone nullable task without project_code succeeds even though tenant_id is stamped.
		$this->create($t1, $registry, 'tasks', ['title' => 'Unassigned']);
		self::assertNull($this->get($t1, $registry, 'tasks', 3, ['project_code'])['project_code']);

		// Tenant 2 cannot reference Tenant 1's ALPHA project code!
		$this->assertDenied(fn () => $this->create($t2, $registry, 'tasks', ['project_code' => 'ALPHA', 'title' => 'Stolen']));
		$this->assertDenied(fn () => $this->create($t2Trusted, $registry, 'tasks', ['project_code' => 'ALPHA', 'title' => 'Stolen']));

		// Tenant 2 CAN create its own ALPHA project and tasks referencing it!
		$this->create($t2, $registry, 'projects', ['code' => 'ALPHA', 'title' => 'T2 Alpha']);
		$this->create($t2, $registry, 'tasks', ['project_code' => 'ALPHA', 'title' => 'T2 Task']);

		// Tenant 2 cannot reference a non-existent code in tenant 2 or forge tenant_id in nested child.
		$this->assertDenied(fn () => $this->create($t2, $registry, 'tasks', ['project_code' => 'NOPE', 'title' => 'Bad']));

		// Forging tenant_id on a nested child whose composite relation also writes tenant_id is rejected before execution.
		try {
			$this->create($t2Trusted, $registry, 'projects', [
				'code' => 'BETA',
				'title' => 'Beta',
				'tasks' => [['title' => 'Forged', 'tenant_id' => 1]],
			]);
			self::fail('Expected forged nested tenant_id to fail.');
		} catch (StateException|AccessDeniedException) {
			$this->addToAssertionCount(1);
		}
		// Forging tenant_id on a standalone create/update with composite FK is rejected with AccessDeniedException.
		$this->assertDenied(fn () => $this->create($t2Trusted, $registry, 'tasks', ['project_code' => 'ALPHA', 'title' => 'Forged', 'tenant_id' => 1]));

		// Update on existing composite-key owner with nested create validates ValueRef against existing parent.
		$this->update($t2, $registry, 'projects', ['tenant_id' => 2, 'code' => 'ALPHA'], [
			'tasks' => [['title' => 'Nested on existing composite owner']],
		]);
		self::assertCount(2, $this->list($t2, $registry, 'tasks', ['id']));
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

		[$runtime, $registry] = $this->buildRuntime($pdo, $defs);
		$t1 = $runtime->forUser($this->t1);
		$t1Trusted = $t1->withoutAuthorization();
		$t2 = $runtime->forUser($this->t2);

		$this->create($t1, $registry, 'regions', ['region_code' => 'us', 'item_code' => 'A1', 'title' => 'T1 US A1']);
		$this->create($t1, $registry, 'regions', ['region_code' => 'us', 'item_code' => 'A2', 'title' => 'T1 US A2']);
		$this->create($t2, $registry, 'regions', ['region_code' => 'eu', 'item_code' => 'A1', 'title' => 'T2 EU A1']);

		// Valid composite insert and nullable-item_code unlinked insert.
		$this->create($t1, $registry, 'links', ['region_code' => 'us', 'item_code' => 'A1', 'label' => 'Link 1']);
		$this->create($t1, $registry, 'links', ['region_code' => 'eu', 'label' => 'Unlinked EU']);

		// Cross-tenant composite insert denied.
		$this->assertDenied(fn () => $this->create($t1, $registry, 'links', ['region_code' => 'eu', 'item_code' => 'A1', 'label' => 'Cross']));
		$this->assertDenied(fn () => $this->create($t1Trusted, $registry, 'links', ['region_code' => 'eu', 'item_code' => 'A1', 'label' => 'Cross']));

		// Partial update changing ONLY item_code to another valid item in same region_code succeeds!
		$this->update($t1, $registry, 'links', 1, ['item_code' => 'A2']);
		self::assertSame('A2', $this->get($t1, $registry, 'links', 1, ['item_code'])['item_code']);

		// Partial update changing ONLY region_code from 'us' to 'eu' (while existing item_code is 'A2' or 'A1') MUST fail!
		$this->update($t1, $registry, 'links', 1, ['item_code' => 'A1']);
		$this->assertDenied(fn () => $this->update($t1, $registry, 'links', 1, ['region_code' => 'eu']));
		$this->assertDenied(fn () => $this->update($t1Trusted, $registry, 'links', 1, ['region_code' => 'eu']));

		// Partial update on unlinked row (item_code is null) changing region_code succeeds.
		$this->update($t1, $registry, 'links', 2, ['region_code' => 'ap']);
		self::assertSame('ap', $this->get($t1, $registry, 'links', 2, ['region_code'])['region_code']);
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

		[$runtime, $registry] = $this->buildRuntime($pdo, $defs);
		$t1 = $runtime->forUser($this->t1);
		$t1Trusted = $t1->withoutAuthorization();
		$t2 = $runtime->forUser($this->t2);
		$t2Trusted = $t2->withoutAuthorization();

		$this->create($t1, $registry, 'owners', ['name' => 'T1 Owner']);
		$this->create($t2, $registry, 'owners', ['name' => 'T2 Owner']);

		$this->create($t1, $registry, 'assets', ['owner_ref' => 1, 'name' => 'Valid']);
		$this->assertDenied(fn () => $this->create($t2, $registry, 'assets', ['owner_ref' => 1, 'name' => 'Cross']));
		$this->assertDenied(fn () => $this->create($t2Trusted, $registry, 'assets', ['owner_ref' => 1, 'name' => 'Cross']));
		$this->assertDenied(fn () => $this->update($t1Trusted, $registry, 'assets', 1, ['owner_ref' => 2]));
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
		$configured = $runtime->withServices($services);
		$t1 = $configured->forUser($this->t1);
		$t2 = $configured->forUser($this->t2);
		$t2Trusted = $t2->withoutAuthorization();

		$this->create($t1, $registry, 'posts', ['title' => 'T1 Post']);
		$this->create($t2, $registry, 'posts', ['title' => 'T2 Post']);

		// Forging a ValueRef pointing to existing T1 Post (id=1) while acting as T2 MUST be rejected!
		$forger->forgedPostId = 1;
		$this->assertDenied(fn () => $this->create($t2, $registry, 'comments', ['post_id' => 2, 'title' => 'Sneaky']));
		$this->assertDenied(fn () => $this->create($t2Trusted, $registry, 'comments', ['post_id' => 2, 'title' => 'Sneaky']));

		// Pointing ValueRef to same-tenant existing Post (id=2) succeeds.
		$forger->forgedPostId = 2;
		$this->create($t2, $registry, 'comments', ['post_id' => 2, 'title' => 'Legit']);
		self::assertCount(1, $this->list($t2, $registry, 'comments', ['id']));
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

		[$runtime, $registry] = $this->buildRuntime($pdo, $defs);
		$t1 = $runtime->forUser($this->t1);
		$t2 = $runtime->forUser($this->t2);
		$t2Trusted = $t2->withoutAuthorization();

		$this->create($t1, $registry, 'posts', ['title' => 'T1 Post', 'tags' => [['name' => 'PHP']]]);
		$this->create($t2, $registry, 'posts', ['title' => 'T2 Post']);
		$this->create($t2, $registry, 'tags', ['name' => 'T2 Tag']);

		// Valid same-tenant junction row succeeds.
		$this->create($t2, $registry, 'post_tags', ['post_id' => 2, 'tag_id' => 2]);

		// Cross-tenant post_id or cross-tenant tag_id on junction row is rejected (no belongsTo declared on post_tags!).
		$this->assertDenied(fn () => $this->create($t2, $registry, 'post_tags', ['post_id' => 1, 'tag_id' => 2]));
		$this->assertDenied(fn () => $this->create($t2Trusted, $registry, 'post_tags', ['post_id' => 2, 'tag_id' => 1]));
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

		[$runtime, $registry] = $this->buildRuntime($pdo, $defs);
		$acme = $runtime->forUser((object) ['id' => 1, 'tenant' => 'org-acme']);
		$globex = $runtime->forUser((object) ['id' => 2, 'tenant' => 'org-globex']);
		$empty = $runtime->forUser((object) ['id' => 3, 'tenant' => '']);

		$this->create($acme, $registry, 'docs', ['title' => 'Acme Doc']);
		self::assertSame([['title' => 'Acme Doc', 'tenant_id' => 'org-acme']], $this->list($acme, $registry, 'docs', ['title', 'tenant_id']));
		self::assertSame([], $this->list($globex, $registry, 'docs', ['title']));
		$this->assertDenied(fn () => $this->list($empty, $registry, 'docs', ['title']));
		$this->assertDenied(fn () => $this->create($acme, $registry, 'docs', ['title' => 'Forged', 'tenant_id' => 'org-globex']));
	}

	public function testMultiRootTenantCheckRunsBeforeValidatorRollsBackAllRootsAndAvoidsRecursiveBehaviors(): void
	{
		$pdo = $this->createPdo([
			'CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, tenant_id INTEGER NOT NULL)',
			'CREATE TABLE comments (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, title TEXT NOT NULL, tenant_id INTEGER NOT NULL)',
		]);

		$spy = new class () extends RegistryBehavior {
			public int $handleCalls = 0;

			public function handle(OperationContext $context, Closure $next, array $options): mixed
			{
				$this->handleCalls++;

				return $next();
			}
		};

		$validator = new class () implements WriteValidatorInterface {
			public int $resultCalls = 0;

			public function validateDraft(FlushDraft $draft): void
			{
			}

			public function validateFlushResult(FlushResult $result): void
			{
				$this->resultCalls++;
			}
		};

		$defs = new Definitions();
		$defs->use($spy::class);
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
		$defs->use(TenantScoped::class);

		$base = (new SqlRuntimeFactory())->create($pdo);
		$runtimeBox = $base;
		$services = BuiltinBehaviors::resolver(
			// Supply a request runtime with behaviors and policies active to prove internal lookups disable both.
			runtime: static function () use (&$runtimeBox): DataRuntime {
				return $runtimeBox;
			},
			tenants: $this->tenantResolver(),
			services: [$spy::class => $spy],
		);
		$registry = $defs->build($services);
		$configured = $base->withServices($services)->withValidator($validator);
		$runtimeBox = $configured->forUser($this->t1);

		$this->create($configured->forUser($this->t1), $registry, 'posts', ['title' => 'T1 Post']);
		$this->create($configured->forUser($this->t2), $registry, 'posts', ['title' => 'T2 Post']);
		$validator->resultCalls = 0;
		$spy->handleCalls = 0;

		// Multi-root batch: root 1 is a valid T2 post, root 2 is a T2 comment referencing T1's post.
		$session = $configured->forUser($this->t2)->session();
		$session->create(['title' => 'Should Roll Back'], $registry->getCollection('posts'));
		$session->create(['post_id' => 1, 'title' => 'Cross Tenant'], $registry->getCollection('comments'));

		$this->assertDenied(static fn () => $session->flush());

		// TenantScoped::beforeCommit() ran BEFORE the validator and rolled back BOTH roots.
		self::assertSame(0, $validator->resultCalls);
		self::assertSame(2, $spy->handleCalls, 'Internal TenantScoped lookup must not trigger recursive behavior dispatch.');
		self::assertFalse($pdo->inTransaction());
		self::assertSame(1, count($this->list($configured->forUser($this->t2), $registry, 'posts', ['id'])));
		self::assertSame(0, count($this->list($configured->forUser($this->t2), $registry, 'comments', ['id'])));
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

	/**
	 * @return array{DataRuntime, Registry}
	 */
	private function buildRuntime(PDO $pdo, Definitions $definitions): array
	{
		$runtime = (new SqlRuntimeFactory())->create($pdo);
		$services = BuiltinBehaviors::resolver(
			runtime: $runtime,
			tenants: $this->tenantResolver(),
		);
		$registry = $definitions->build($services);

		return [$runtime->withServices($services), $registry];
	}

	/** @param array<string, mixed> $data */
	private function create(DataRuntime $runtime, Registry $registry, string $collection, array $data): void
	{
		$session = $runtime->session();
		$session->create($data, $registry->getCollection($collection));
		$session->flush();
	}

	/**
	 * @param Key|array<string, mixed>|int|string $key
	 * @param array<string, mixed> $data
	 */
	private function update(DataRuntime $runtime, Registry $registry, string $collection, Key|array|int|string $key, array $data): void
	{
		$session = $runtime->session();
		$target = $registry->getCollection($collection);
		self::assertNotNull($target);
		$session->update($data, $target)->identity($target->getKey($key));
		$session->flush();
	}

	/**
	 * @param list<string> $fields
	 * @return array<string, mixed>|null
	 */
	private function get(DataRuntime $runtime, Registry $registry, string $collection, int $id, array $fields): ?array
	{
		$target = $registry->getCollection($collection);
		self::assertNotNull($target);
		$query = $runtime->query($target);
		$query->select(...array_map($query->field(...), $fields));

		/** @var array<string, mixed>|null */
		return $query->fetchOne($id);
	}

	/**
	 * @param list<string> $fields
	 * @return list<array<string, mixed>>
	 */
	private function list(DataRuntime $runtime, Registry $registry, string $collection, array $fields): array
	{
		$target = $registry->getCollection($collection);
		self::assertNotNull($target);
		$query = $runtime->query($target);
		$query->select(...array_map($query->field(...), $fields));

		/** @var list<array<string, mixed>> */
		return $query->fetchAll();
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
