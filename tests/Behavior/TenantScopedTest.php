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
use ON\Data\Behavior\WriteBehaviorInterface;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\DefinitionNode;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\MetadataTrait;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\FixedTargetRelationInterface;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Definition\Relation\ForeignKeySpec;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Definition\Relation\ResolvesRelationMembers;
use ON\Data\Key;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Hook\HooksInterface;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Relation\Loader\BelongsToLoader;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Record\Record;
use ON\Data\Record\ValueRef;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\ON\Data\Fixture\CustomFieldType;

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

	#[TestWith([false])]
	#[TestWith([true])]
	public function testInvalidReferenceReportsRelationDuringTenantValidation(bool $pivot): void
	{
		$defs = new Definitions();
		$defs->use(TenantScoped::class);
		$posts = $defs->collection('posts')->primaryKey('id')->field('id', 'int')->end();
		if ($pivot) {
			$posts->manyToMany('related', 'missing_target')->innerKey('id')->outerKey('id')
				->through('missing')->innerKey('post_id')->outerKey('tag_id');
		} else {
			$posts->hasMany('related', 'missing')->innerKey('id')->outerKey('post_id');
		}

		$this->expectException(RelationException::class);
		$this->expectExceptionMessage('posts.related');
		$this->buildRuntime($this->createPdo([]), $defs);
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
		$session = $t2->session($registry);
		$post = $session->identify($registry->getCollection('posts'), 2);
		$session->relation($post, 'comments')->attach($session->create(['title' => 'Nested on existing T2'], $registry->getCollection('comments')));
		$session->flush();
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
		} catch (AccessDeniedException) {
			$this->addToAssertionCount(1);
		} catch (RuntimeException $error) {
			self::assertSame("Shared column agreement failed on 'tasks.tenant_id'.", $error->getMessage());
		}
		// Forging tenant_id on a standalone create/update with composite FK is rejected with AccessDeniedException.
		$this->assertDenied(fn () => $this->create($t2Trusted, $registry, 'tasks', ['project_code' => 'ALPHA', 'title' => 'Forged', 'tenant_id' => 1]));

		// Update on existing composite-key owner with nested create validates ValueRef against existing parent.
		$session = $t2->session($registry);
		$project = $session->identify($registry->getCollection('projects'), ['tenant_id' => 2, 'code' => 'ALPHA']);
		$session->relation($project, 'tasks')->attach(
			$session->create(['title' => 'Nested on existing composite owner'], $registry->getCollection('tasks')),
		);
		$session->flush();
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
		$custom = $assets->relation('custom_owner', CustomSpecRelation::class)
			->metadata('query.loader', BelongsToLoader::class);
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

	#[TestWith([false, false])]
	#[TestWith([true, false])]
	#[TestWith([false, true])]
	#[TestWith([true, true])]
	public function testFinalTenantReadBatches128UpdatesAndDetectsLateTrigger(bool $observe, bool $moveFirst): void
	{
		$pdo = $this->createPdo([
			'CREATE TABLE items (id INTEGER PRIMARY KEY, label TEXT NOT NULL, tenant_id INTEGER NOT NULL)',
			"WITH RECURSIVE ids(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM ids WHERE n < 128)
				INSERT INTO items SELECT n, 'before', 2 FROM ids",
			'CREATE TRIGGER normalize AFTER UPDATE OF label ON items BEGIN
				UPDATE items SET label = upper(NEW.label) WHERE id = NEW.id;
			END',
		]);
		if ($moveFirst) {
			$pdo->exec('CREATE TRIGGER move_first AFTER UPDATE OF label ON items WHEN NEW.id = 128 BEGIN
				UPDATE items SET tenant_id = 1 WHERE id = 1;
			END');
		}

		$defs = new Definitions();
		$defs->use(TenantScoped::class);
		$defs->collection('items')->primaryKey('id')->policy(AllowAllPolicy::class)
			->field('id', 'int')->end()
			->field('label', 'string')->end();
		[$runtime, $registry] = $this->buildRuntime($pdo, $defs);
		$session = $runtime->forUser($this->t2)->session($registry);
		$observed = [];
		if ($observe) {
			$session->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use (&$observed): void {
				$found = false;
				$observed[] = $after->provisionalField($outcome->command->getRecord(), 'label', $found);
				self::assertTrue($found);
			});
		}
		for ($id = 1; $id <= 128; $id++) {
			$session->update(['label' => "after-{$id}"], $registry->getCollection('items'))->identity($id);
		}

		$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [TenantLookupStatement::class]);
		TenantLookupStatement::$parameterCounts = [];
		if ($moveFirst) {
			$this->assertDenied(static fn () => $session->flush());
			self::assertSame(128, (int) $pdo->query("SELECT COUNT(*) FROM items WHERE tenant_id = 2 AND label = 'before'")->fetchColumn());
		} else {
			self::assertTrue($session->flush());
			self::assertCount(257, TenantLookupStatement::$parameterCounts);
			self::assertSame(128, (int) $pdo->query("SELECT COUNT(*) FROM items WHERE label = 'AFTER-' || id")->fetchColumn());
		}
		self::assertCount($observe ? 128 : 0, $observed);
		if ($observe) {
			self::assertSame('AFTER-1', $observed[0]);
		}
	}

	public function testCompositeOwnerAndReferenceReadsAreBatchedAndRequireEntireTuples(): void
	{
		$pdo = $this->createPdo([
			'CREATE TABLE targets (a INTEGER, b INTEGER, tenant_id INTEGER NOT NULL, PRIMARY KEY (a, b))',
			'CREATE TABLE links (a INTEGER, b INTEGER, ref_a INTEGER, ref_b INTEGER, label TEXT, tenant_id INTEGER NOT NULL, PRIMARY KEY (a, b))',
			'WITH RECURSIVE ids(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM ids WHERE n < 401)
				INSERT INTO targets SELECT n, n, 2 FROM ids',
			'INSERT INTO targets VALUES (1, 2, 1)',
			"INSERT INTO links SELECT a, b, a, b, 'before', 2 FROM targets WHERE tenant_id = 2",
			"INSERT INTO links VALUES (402, 402, 402, NULL, 'before', 2)",
		]);
		$defs = new Definitions();
		$defs->use(TenantScoped::class);
		$defs->collection('targets')->primaryKey('first', 'second')->policy(AllowAllPolicy::class)
			->field('first', 'int')->column('a')->end()
			->field('second', 'int')->column('b')->end();
		$defs->collection('links')->primaryKey('first', 'second')->policy(AllowAllPolicy::class)
			->field('first', 'int')->column('a')->end()
			->field('second', 'int')->column('b')->end()
			->field('ref_first', 'int')->column('ref_a')->end()
			->field('ref_second', 'int')->column('ref_b')->nullable(true)->end()
			->field('label', 'string')->end()
			->belongsTo('target', 'targets')->innerKey(['ref_first', 'ref_second'])->outerKey(['first', 'second'])
				->foreignKey(false)->end();
		[$runtime, $registry] = $this->buildRuntime($pdo, $defs);
		$runtime = $runtime->forUser($this->t2);
		$links = $registry->getCollection('links');

		$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [TenantLookupStatement::class]);
		TenantLookupStatement::$parameterCounts = [];
		$session = $runtime->session($registry);
		$session->on(ExecutionHook::After, static function (): void {
			// Count final validation alone, excluding the command's own scope checks.
			TenantLookupStatement::$parameterCounts = [];
		});
		$session->bulk($links)->all()->update(['label' => 'valid']);
		self::assertTrue($session->flush());
		$parameters = TenantLookupStatement::$parameterCounts;
		sort($parameters);
		self::assertSame([3, 5, 801, 801], $parameters);
		self::assertSame(402, (int) $pdo->query("SELECT COUNT(*) FROM links WHERE label = 'valid'")->fetchColumn());

		$pdo->exec("CREATE TRIGGER cross_reference AFTER UPDATE OF label ON links WHEN NEW.a = 1 BEGIN
			UPDATE links SET ref_b = 2 WHERE a = 1 AND b = 1;
		END");
		$session = $runtime->session($registry);
		$session->bulk($links)->all()->update(['label' => 'invalid']);
		$this->assertDenied(static fn () => $session->flush());
		self::assertSame(402, (int) $pdo->query("SELECT COUNT(*) FROM links WHERE label = 'valid'")->fetchColumn());
		self::assertSame(1, (int) $pdo->query('SELECT ref_b FROM links WHERE a = 1 AND b = 1')->fetchColumn());
	}

	#[TestWith(['string', 'NOCASE'])]
	#[TestWith(['custom', 'BINARY'])]
	public function testReferenceBatchPreservesDatabaseCollationAndTargetConversion(string $type, string $collation): void
	{
		$pdo = $this->createPdo([
			"CREATE TABLE targets (code TEXT COLLATE {$collation} PRIMARY KEY, tenant_id INTEGER NOT NULL)",
			'CREATE TABLE links (id INTEGER PRIMARY KEY, target_code TEXT NOT NULL, tenant_id INTEGER NOT NULL)',
			"INSERT INTO targets VALUES ('north', 2), ('south', 2), ('west', 1)",
		]);
		$defs = new Definitions();
		$defs->use(TenantScoped::class);
		$defs->collection('targets')->primaryKey('code')->policy(AllowAllPolicy::class)
			->field('code', $type)->end();
		$defs->collection('links')->primaryKey('id')->policy(AllowAllPolicy::class)
			->field('id', 'int')->end()
			->field('target_code', $type)->end()
			->belongsTo('target', 'targets')->innerKey('target_code')->outerKey('code')->foreignKey(false)->end();
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->register(CustomFieldType::class);
		[$runtime, $registry] = $this->buildRuntime($pdo, $defs, $gateway);
		$runtime = $runtime->forUser($this->t2);
		$links = $registry->getCollection('links');

		$session = $runtime->session($registry);
		$session->create(['id' => 1, 'target_code' => 'NORTH'], $links);
		$session->create(['id' => 2, 'target_code' => 'South'], $links);
		self::assertTrue($session->flush());

		$session = $runtime->session($registry);
		$session->update(['target_code' => 'WEST'], $links)->identity(1);
		$session->update(['target_code' => 'SOUTH'], $links)->identity(2);
		$this->assertDenied(static fn () => $session->flush());
		self::assertSame($type === 'custom' ? ['north', 'south'] : ['NORTH', 'South'], $pdo->query('SELECT target_code FROM links ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
	}

	public function testFinalReferenceCheckAcceptsRepairInScheduledRound(): void
	{
		[$pdo, $runtime, $registry] = $this->runtimeWithLinkedComments();
		$comments = $registry->getCollection('comments');
		$session = $runtime->session($registry);
		$repaired = false;
		$session->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($comments, &$repaired): void {
			if (! $repaired) {
				$repaired = true;
				$after->schedule(ChangeSet::update($comments)->all()->set('post_id', 3));
			}
		});
		$session->update(['post_id' => 1], $comments)->identity(10);

		self::assertTrue($session->flush());
		self::assertSame(3, (int) $pdo->query('SELECT post_id FROM comments WHERE id = 10')->fetchColumn());
	}

	public function testTriggerCannotRedirectAnUntouchedForeignKeyOrMoveTheOwner(): void
	{
		[$pdo, $runtime, $registry] = $this->runtimeWithLinkedComments();
		$pdo->exec("CREATE TRIGGER redirect_comment AFTER UPDATE OF title ON comments WHEN NEW.title = 'redirect' BEGIN UPDATE comments SET post_id = 1 WHERE id = NEW.id; END");
		$pdo->exec("CREATE TRIGGER move_comment AFTER INSERT ON comments WHEN NEW.title = 'move' BEGIN UPDATE comments SET tenant_id = 1 WHERE id = NEW.id; END");

		$this->assertDenied(fn () => $this->update($runtime, $registry, 'comments', 10, ['title' => 'redirect']));
		$this->assertDenied(fn () => $this->create($runtime, $registry, 'comments', ['post_id' => 2, 'title' => 'move']));
		self::assertSame([['id' => 10, 'post_id' => 2, 'title' => 'Original']], $this->list($runtime, $registry, 'comments', ['id', 'post_id', 'title']));
		self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM comments')->fetchColumn());
	}

	public function testCollectiveUpdatesAreScopedAndScheduledCrossTenantChangesRollBack(): void
	{
		[$pdo, $runtime, $registry] = $this->runtimeWithLinkedComments();
		$pdo->exec("INSERT INTO comments (id, post_id, title, tenant_id) VALUES (11, 2, 'Other', 2), (12, 1, 'Private', 1)");
		$comments = $registry->getCollection('comments');
		$posts = $registry->getCollection('posts');
		$session = $runtime->session($registry);
		$session->bulk($comments)->all()->update(['post_id' => 3, 'title' => 'Shared']);
		$session->flush();
		self::assertSame([3, 3, 1], $pdo->query('SELECT post_id FROM comments ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));

		$session = $runtime->session($registry);
		$session->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($posts, $comments): void {
			if ($outcome->command->getCollection() === $posts) {
				$after->schedule(ChangeSet::update($comments)->all()->set('post_id', 1));
			}
		});
		$session->update(['title' => 'Should roll back'], $posts)->identity(2);
		$this->assertDenied(static fn () => $session->flush());
		self::assertSame('Current tenant', $pdo->query('SELECT title FROM posts WHERE id = 2')->fetchColumn());
		self::assertSame([3, 3, 1], $pdo->query('SELECT post_id FROM comments ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));

		$session = $runtime->session($registry);
		$session->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($comments): void {
			if ($outcome->command->kind === ChangeOperation::Update) {
				$after->schedule(ChangeSet::delete($comments)->all());
			}
		});
		$session->update(['title' => 'Before delete'], $comments)->identity(10);
		$session->flush();
		self::assertSame([12], $pdo->query('SELECT id FROM comments')->fetchAll(PDO::FETCH_COLUMN));
	}

	public function testDirectSessionScopesCollectiveDeleteWithoutReturning(): void
	{
		[$pdo, $runtime, $registry] = $this->runtimeWithLinkedComments();
		$pdo->exec("INSERT INTO comments (id, post_id, title, tenant_id) VALUES (12, 1, 'Private', 1)");
		$services = BuiltinBehaviors::resolver(
			runtime: $runtime,
			tenants: new class () implements TenantResolverInterface {
				public function resolve(mixed $user): int
				{
					return 2;
				}
			},
		);
		$session = new Session($runtime->database(), $registry, services: $services);
		$session->on(ExecutionHook::After, static function (Outcome $outcome): void {
			self::assertSame(ChangeOperation::Delete, $outcome->command->kind);
			self::assertTrue($outcome->command->returning->isEmpty());
			self::assertSame(1, $outcome->affectedRows);
			self::assertSame([], $outcome->getRows());
		});
		$session->bulk($registry->getCollection('comments'))->all()->delete();
		$session->flush();
		self::assertSame([12], $pdo->query('SELECT id FROM comments')->fetchAll(PDO::FETCH_COLUMN));
	}

	public function testIndividualDeleteAfterBulkOnlyRetiresItsOwnTenantCheck(): void
	{
		[$pdo, $runtime, $registry] = $this->runtimeWithLinkedComments();
		$pdo->exec("INSERT INTO comments (id, post_id, title, tenant_id) VALUES (11, 2, 'Other', 2)");
		$comments = $registry->getCollection('comments');
		$session = $runtime->session($registry);
		$session->bulk($comments)->all()->update(['title' => 'Published']);
		$session->delete($session->identify($comments, 10));

		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame(['Original', 'Other'], $pdo->query('SELECT title FROM comments ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
		self::assertTrue($session->flush());
		self::assertSame([11 => 'Published'], $pdo->query('SELECT id, title FROM comments')->fetchAll(PDO::FETCH_KEY_PAIR));
	}

	public function testIndividualDeleteCannotExcuseAnotherMissingUpdatedRow(): void
	{
		[$pdo, $runtime, $registry] = $this->runtimeWithLinkedComments();
		$pdo->exec("INSERT INTO comments (id, post_id, title, tenant_id) VALUES (11, 2, 'Other', 2)");
		$pdo->exec('CREATE TRIGGER delete_other AFTER DELETE ON comments WHEN OLD.id = 11 BEGIN DELETE FROM comments WHERE id = 10; END');
		$session = $runtime->session($registry);
		$comments = $registry->getCollection('comments');
		$session->bulk($comments)->all()->update(['title' => 'Published']);
		$session->delete($session->identify($comments, 11));

		$this->assertDenied(static fn () => $session->flush());
		self::assertSame(['Original', 'Other'], $pdo->query('SELECT title FROM comments ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
	}

	public function testCollectiveDeleteMustProveItDeletedTheUpdatedRow(): void
	{
		[$pdo, $runtime, $registry] = $this->runtimeWithLinkedComments();
		$pdo->exec("INSERT INTO comments (id, post_id, title, tenant_id) VALUES (11, 2, 'Other', 2)");
		$pdo->exec('CREATE TRIGGER delete_other_comment AFTER DELETE ON comments WHEN OLD.id = 11 BEGIN DELETE FROM comments WHERE id = 10; END');

		$comments = $registry->getCollection('comments');
		$session = $runtime->session($registry);
		$session->update(['title' => 'Should roll back'], $comments)->identity(10);
		$delete = $session->bulk($comments);
		$delete->where($delete->field('id')->eq(11))->delete();

		$this->assertDenied(static fn () => $session->flush());
		self::assertSame(['Original', 'Other'], $pdo->query('SELECT title FROM comments ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
	}

	/** @return array{PDO, DataRuntime, Registry} */
	private function runtimeWithLinkedComments(): array
	{
		$pdo = $this->createPdo([
			'CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, tenant_id INTEGER NOT NULL)',
			'CREATE TABLE comments (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, title TEXT NOT NULL, tenant_id INTEGER NOT NULL)',
			"INSERT INTO posts (id, title, tenant_id) VALUES (1, 'Other tenant', 1), (2, 'Current tenant', 2), (3, 'Same tenant', 2)",
			"INSERT INTO comments (id, post_id, title, tenant_id) VALUES (10, 2, 'Original', 2)",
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
		$defs->use(TenantScoped::class);
		[$runtime, $registry] = $this->buildRuntime($pdo, $defs);

		return [$pdo, $runtime->forUser($this->t2)->withoutAuthorization(), $registry];
	}

	public function testMultiRootTenantCheckRunsBeforeValidatorRollsBackAllRootsAndAvoidsRecursiveBehaviors(): void
	{
		$pdo = $this->createPdo([
			'CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, tenant_id INTEGER NOT NULL)',
			'CREATE TABLE comments (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, title TEXT NOT NULL, tenant_id INTEGER NOT NULL)',
		]);

		$spy = new class () extends RegistryBehavior {
			public int $readScopeCalls = 0;

			public function operationScope(OperationContext $context, ScopeContext $scope, array $options): ?Scope
			{
				if (in_array($context->operation, [Action::Get, Action::List], true)) {
					$this->readScopeCalls++;
				}

				return null;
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
		$services = BuiltinBehaviors::resolver(
			tenants: $this->tenantResolver(),
			services: [$spy::class => $spy],
		);
		$registry = $defs->build($services);
		$configured = $base->withServices($services);

		foreach ([$this->t1, $this->t2] as $user) {
			$seed = $configured->forUser($user)->session($registry);
			$seed->create(['title' => 'Seed Post'], $registry->getCollection('posts'));
			$seed->flush();
		}
		$spy->readScopeCalls = 0;

		// Multi-root batch: root 1 is a valid T2 post, root 2 is a T2 comment referencing T1's post.
		$session = $configured->forUser($this->t2)->session($registry);
		$validationCalls = 0;
		$session->on(ReportHook::BeforeCommit, static function () use (&$validationCalls): void {
			$validationCalls++;
		});
		$session->create(['title' => 'Should Roll Back'], $registry->getCollection('posts'));
		$session->create(['post_id' => 1, 'title' => 'Cross Tenant'], $registry->getCollection('comments'));

		$this->assertDenied(static fn () => $session->flush());

		// The tenant report hook vetoes the transaction before the session report hook.
		self::assertSame(0, $validationCalls);
		self::assertSame(0, $spy->readScopeCalls, 'Internal TenantScoped lookup must not trigger recursive behavior dispatch.');
		self::assertFalse($pdo->inTransaction());
		self::assertSame(1, count($this->list($configured->forUser($this->t2), $registry, 'posts', ['id'])));
		self::assertSame(0, count($this->list($configured->forUser($this->t2), $registry, 'comments', ['id'])));
		self::assertSame(2, $spy->readScopeCalls);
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
	private function buildRuntime(PDO $pdo, Definitions $definitions, ?ConversionGateway $gateway = null): array
	{
		$runtime = (new SqlRuntimeFactory())->create($pdo, $gateway);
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
		$session = $runtime->session($registry);
		$session->create($data, $registry->getCollection($collection));
		$session->flush();
	}

	/**
	 * @param Key|array<string, mixed>|int|string $key
	 * @param array<string, mixed> $data
	 */
	private function update(DataRuntime $runtime, Registry $registry, string $collection, Key|array|int|string $key, array $data): void
	{
		$session = $runtime->session($registry);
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
final class TenantLookupStatement extends PDOStatement
{
	/** @var list<int> */
	public static array $parameterCounts = [];

	protected function __construct()
	{
	}

	public function execute(?array $params = null): bool
	{
		self::$parameterCounts[] = substr_count($this->queryString, '?');

		return parent::execute($params);
	}
}

final class CustomSpecRelation extends DefinitionNode implements FixedTargetRelationInterface
{
	use ResolvesRelationMembers;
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

/** Injects a reference to an existing record during command enrichment. */
final class ForgedValueRefBehavior extends Behavior implements WriteBehaviorInterface
{
	public ?int $forgedPostId = null;

	public function register(HooksInterface $hooks, CollectionInterface $collection, array $options, mixed $user, DataRuntime $runtime): void
	{
		$posts = $collection->getRegistry()->getCollection('posts');
		$hooks->on(CommandHook::Enrich, function (Command $command) use ($posts): void {
			if ($posts !== null && $this->forgedPostId !== null && $command->kind === ChangeOperation::Create) {
				$post = new Record($posts, $posts->getKey($this->forgedPostId));
				$command->values->set('post_id', ValueRef::keyOf($post));
			}
		});
	}
}
