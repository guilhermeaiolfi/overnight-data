<?php

declare(strict_types=1);

namespace Tests\ON\Data\Runtime;

use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Operation\QueryScopePlanner;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use function ON\Data\Query\x;
use ON\Data\Support\SimpleServiceResolver;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;
use UnitEnum;

/**
 * Regression tests for Audit Finding (2):
 * - Source-aware scope planning for root vs nested/self-relations including filters (JOIN & EXISTS)
 * - Different predicates with the SAME NAME must remain distinct, even for standard permissions
 * - Base, required, and membership-restricting scopes preserved on both root and nested queries
 * - Shared planner usable directly by future REST/GraphQL adapters and derived count queries
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class SourceAwareScopePlanningTest extends TestCase
{
	private SqliteMemoryHarness $db;
	private Registry $registry;
	private SimpleServiceResolver $services;
	private QueryScopePlanner $planner;

	protected function setUp(): void
	{
		$this->db = SqliteMemoryHarness::create();
		$this->db->exec('CREATE TABLE nodes (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			tenant_id INTEGER NOT NULL,
			parent_id INTEGER,
			title TEXT NOT NULL,
			status TEXT NOT NULL
		)');
		$this->db->exec('CREATE TABLE node_links (
			source_id INTEGER NOT NULL,
			target_id INTEGER NOT NULL,
			active INTEGER NOT NULL DEFAULT 1,
			PRIMARY KEY (source_id, target_id)
		)');
		$this->db->exec('CREATE TABLE composite_nodes (
			tenant_id INTEGER NOT NULL,
			code TEXT NOT NULL,
			parent_code TEXT,
			status TEXT NOT NULL,
			PRIMARY KEY (tenant_id, code)
		)');

		$this->services = new SimpleServiceResolver();
		$definitions = new Definitions();
		$definitions->collection('nodes')
			->policy(AllowAllPolicy::class)
			->use(SameNameSplitScopeBehavior::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->end()
			->field('parent_id', 'int')->nullable(true)->end()
			->field('title', 'string')->end()
			->field('status', 'string')->end()
			->belongsTo('parent', 'nodes')->innerKey('parent_id')->outerKey('id')->nullable(true)->foreignKey(false)->end()
			->hasOne('featuredChild', 'nodes')->innerKey('id')->outerKey('parent_id')->nullable(true)->foreignKey(false)->end()
			->hasMany('children', 'nodes')->innerKey('id')->outerKey('parent_id')->foreignKey(false)->end()
			->relation('relatedNodes', M2MRelation::class)->collection('nodes')
				->innerKey('id')->outerKey('id')
				->through('node_links')->innerKey('source_id')->outerKey('target_id')->end()->end();

		$definitions->collection('node_links')
			->policy(AllowAllPolicy::class)
			->use(ActiveLinkScopeBehavior::class)
			->primaryKey('source_id', 'target_id')
			->field('source_id', 'int')->end()
			->field('target_id', 'int')->end()
			->field('active', 'int')->end();

		$definitions->collection('composite_nodes')
			->policy(AllowAllPolicy::class)
			->use(SameNameSplitScopeBehavior::class)
			->primaryKey('tenant_id', 'code')
			->field('tenant_id', 'int')->end()
			->field('code', 'string')->end()
			->field('parent_code', 'string')->nullable(true)->end()
			->field('status', 'string')->end();

		$this->registry = $definitions->build($this->services);
		$behaviors = new BehaviorResolver($this->services);
		$policies = new PolicyResolver($this->services);
		$this->planner = new QueryScopePlanner($behaviors, $policies);

		// Seed tenant 1 & tenant 2 nodes with mixed draft/published statuses.
		// 1: published parent (tenant 1)
		// 2: draft root with published parent 1 (tenant 1)
		// 3: draft child of 2 (tenant 1) — must be hidden in nested relations!
		// 4: published child of 2 (tenant 1) — must be visible in nested relations!
		// 5: draft root with draft parent 3 (tenant 1) — parent must be null in nested!
		// 6: draft root in tenant 2 — must be excluded by base tenant scope!
		$this->db->exec("INSERT INTO nodes (id, tenant_id, parent_id, title, status) VALUES
			(1, 1, NULL, 'Published Parent', 'published'),
			(2, 1, 1, 'Draft Root', 'draft'),
			(3, 1, 2, 'Draft Child', 'draft'),
			(4, 1, 2, 'Published Child', 'published'),
			(5, 1, 3, 'Draft With Draft Parent', 'draft'),
			(6, 2, NULL, 'Other Tenant Draft', 'draft')");

		// Links from node 2 (draft root):
		// -> 1 (published, active=1): visible in M2M
		// -> 3 (draft, active=1): hidden because nested M2M target uses nested 'published' scope!
		// -> 4 (published, active=0): hidden because node_links has active=1 membership scope!
		$this->db->exec('INSERT INTO node_links (source_id, target_id, active) VALUES
			(2, 1, 1),
			(2, 3, 1),
			(2, 4, 0)');
	}

	public function testSameNameDifferentPredicatesRemainDistinctForStandardPermissionsAcrossAllSelfRelations(): void
	{
		// Standard Action::List: operationScope returns name 'visibility' => status='draft',
		// while nested scope() returns SAME NAME 'visibility' => status='published'!
		$baseTenant = ScopeSet::empty()->with(
			$this->nodes(),
			new Scope('base.tenant', static fn (FieldSourceInterface $s) => x()->eq($s->field('tenant_id'), 1), required: true),
		);
		$nodes = $this->registry->getCollection('nodes');
		$runtime = $this->db->database->withScopes($baseTenant)->withServices($this->services)->forUser(null);

		$query = $runtime->query($nodes);
		$query->select($query->field('id'), $query->field('title'));
		foreach (['parent', 'children', 'relatedNodes'] as $name) {
			$query->relation($name)->select('id', 'title');
		}
		$rows = $query->fetchAll();

		// Only tenant 1 draft rows at root (2, 3, 5). Tenant 2 (6) and published (1, 4) are excluded!
		self::assertSame([2, 3, 5], array_column($rows, 'id'));

		// Row 2 (Draft Root):
		// - parent (BelongsTo JOIN): id 1 (published) -> visible!
		// - children (HasMany SEPARATE_QUERY): only id 4 (published), NOT id 3 (draft)!
		// - relatedNodes (M2M SEPARATE_QUERY + membership scope): only id 1 (published & active link)!
		self::assertSame(['id' => 1, 'title' => 'Published Parent'], $rows[0]['parent']);
		self::assertSame([['id' => 4, 'title' => 'Published Child']], $rows[0]['children']);
		self::assertSame([['id' => 1, 'title' => 'Published Parent']], $rows[0]['relatedNodes']);

		// Row 3 (Draft Child whose parent is Draft Root 2): parent is draft -> null (parent NOT dropped!).
		self::assertNull($rows[1]['parent']);
		self::assertSame([], $rows[1]['children']);

		// Row 5 (Draft With Draft Parent 3): parent is draft -> null!
		self::assertNull($rows[2]['parent']);

		// Self-referencing HasOne (JOIN): node 2 has draft child 3 and published child 4;
		// nested scope picks ONLY published child 4!
		$query = $runtime->query($nodes);
		$query->select($query->field('id'));
		$query->relation('featuredChild')->select('id', 'title');
		$withHasOne = $query->fetchOne(2);
		self::assertSame(['id' => 2, 'featuredChild' => ['id' => 4, 'title' => 'Published Child']], $withHasOne);
	}

	public function testSameNamePredicatesAndSelfM2mWorkForCustomPermissionsIncludingNullRootScope(): void
	{
		// Custom permission ViewAll: operationScope returns NULL on root (sees draft + published),
		// while nested scope() STILL enforces status='published'!
		$baseTenant = ScopeSet::empty()->with(
			$this->nodes(),
			new Scope('base.tenant', static fn (FieldSourceInterface $s) => x()->eq($s->field('tenant_id'), 1), required: true),
		);
		$nodes = $this->registry->getCollection('nodes');
		$runtime = $this->db->database->withScopes($baseTenant)->withServices($this->services)->forUser(null);

		$query = $runtime->query($nodes, NodeScopePermission::ViewAll);
		$query->select($query->field('id'), $query->field('status'));
		$query->relation('children')->select('id', 'status');
		$query->relation('relatedNodes')->select('id', 'status');
		$rows = $query->fetchAll();

		self::assertIsArray($rows);
		// Root sees ALL 5 tenant-1 rows (both published & draft), never tenant-2 (6)!
		self::assertSame([1, 2, 3, 4, 5], array_column($rows, 'id'));
		// Node 2 still sees ONLY published children (4) and published active M2M links (1)!
		self::assertSame([['id' => 4, 'status' => 'published']], $rows[1]['children']);
		self::assertSame([['id' => 1, 'status' => 'published']], $rows[1]['relatedNodes']);
	}

	public function testSharedPlannerAppliesNestedScopesToSelfRelationExistsAndJoinedFilters(): void
	{
		$nodes = $this->nodes();
		$links = $this->registry->getCollection('node_links');
		self::assertInstanceOf(CollectionInterface::class, $links);

		$baseTenant = ScopeSet::empty()->with(
			$nodes,
			new Scope('base.tenant', static fn (FieldSourceInterface $s) => x()->eq($s->field('tenant_id'), 1), required: true),
		);
		$context = new OperationContext($nodes, Action::List);
		$scopeContext = $this->planner->plan($baseTenant, [$nodes, $links], null, $context);
		$scopedRuntime = $this->db->database->withoutBehaviors()->withScopeContext($scopeContext);

		// 1. EXISTS filter on self-relation 'children' (WITHOUT selecting 'children'!).
		// Node 2 has draft child 3 and published child 4.
		// Filtering for EXISTS children WHERE title = 'Draft Child' MUST return [] (nested scope hides drafts!).
		$existsDraft = $scopedRuntime->query($nodes);
		$existsDraft->select($existsDraft->field('id'));
		$existsDraft->where(x()->exists($existsDraft->relatedQuery(
			$existsDraft->relation('children'),
			static fn ($childQuery) => $childQuery->where(x()->eq($childQuery->field('title'), 'Draft Child')),
		)));
		self::assertSame([], $existsDraft->fetchAll());

		// Filtering for EXISTS children WHERE title = 'Published Child' MUST return node 2!
		$existsPublished = $scopedRuntime->query($nodes);
		$existsPublished->select($existsPublished->field('id'));
		$existsPublished->where(x()->exists($existsPublished->relatedQuery(
			$existsPublished->relation('children'),
			static fn ($childQuery) => $childQuery->where(x()->eq($childQuery->field('title'), 'Published Child')),
		)));
		self::assertSame([['id' => 2]], $existsPublished->fetchAll());

		// 2. Joined FieldRef filter on self-relation 'parent' (WITHOUT selecting 'parent'!).
		// Node 5's parent is node 3 ('Draft Child', status='draft') -> MUST NOT match!
		$joinedDraftParent = $scopedRuntime->query($nodes);
		$joinedDraftParent->select($joinedDraftParent->field('id'));
		$joinedDraftParent->where(x()->eq($joinedDraftParent->relation('parent')->field('title'), 'Draft Child'));
		self::assertSame([], $joinedDraftParent->fetchAll());

		// Node 2's parent is node 1 ('Published Parent', status='published') -> MUST match!
		$joinedPublishedParent = $scopedRuntime->query($nodes);
		$joinedPublishedParent->select($joinedPublishedParent->field('id'));
		$joinedPublishedParent->where(x()->eq($joinedPublishedParent->relation('parent')->field('title'), 'Published Parent'));
		self::assertSame([['id' => 2]], $joinedPublishedParent->fetchAll());

		// 3. Base required scope survives withoutScope('*') on BOTH root and nested!
		self::assertSame(['base.tenant'], array_column($scopeContext->without('*')->activeForRoot($nodes), 'name'));
		self::assertSame(['base.tenant'], array_column($scopeContext->without('*')->activeFor($nodes), 'name'));

		// 4. Membership restriction knowledge stays accurate for nested relations (M2M + target).
		self::assertTrue($scopeContext->restrictsRelation($nodes->getRelation('relatedNodes')));
		self::assertTrue($scopeContext->restrictsRelation($nodes->getRelation('children')));
	}

	public function testDerivedCountQueryPreservesRootScopesOnCompositePrimaryKey(): void
	{
		$this->db->exec("INSERT INTO composite_nodes (tenant_id, code, status) VALUES
			(1, 'a', 'draft'),
			(1, 'b', 'draft'),
			(1, 'c', 'published'),
			(2, 'd', 'draft')");

		$composite = $this->registry->getCollection('composite_nodes');
		self::assertInstanceOf(CollectionInterface::class, $composite);

		$baseTenant = ScopeSet::empty()->with(
			$composite,
			new Scope('base.tenant', static fn (FieldSourceInterface $s) => x()->eq($s->field('tenant_id'), 1), required: true),
		);
		$context = new OperationContext($composite, Action::List);
		$scopeContext = $this->planner->plan($baseTenant, [$composite], null, $context);

		// Composite-PK count() wraps the inner query in a DerivedSelectQuery; root 'draft' scope MUST survive!
		self::assertSame(2, $this->db->database->withoutBehaviors()->withScopeContext($scopeContext)->query($composite)->count());
	}

	private function nodes(): CollectionInterface
	{
		$nodes = $this->registry->getCollection('nodes');
		self::assertInstanceOf(CollectionInterface::class, $nodes);

		return $nodes;
	}
}

enum NodeScopePermission
{
	case ViewAll;
}

final class SameNameSplitScopeBehavior extends Behavior
{
	public function operationFor(UnitEnum $permission, array $options): ?Action
	{
		return $permission === NodeScopePermission::ViewAll ? Action::List : null;
	}

	public function scope(mixed $user, ScopeContext $scope, array $options): Scope
	{
		return new Scope('visibility', static fn (FieldSourceInterface $s) => x()->eq($s->field('status'), 'published'));
	}

	public function operationScope(OperationContext $context, ScopeContext $scope, array $options): ?Scope
	{
		if ($context->permission === NodeScopePermission::ViewAll) {
			return null;
		}

		// Standard Action::List / Action::Get returns a DIFFERENT predicate with the EXACT SAME NAME!
		return new Scope('visibility', static fn (FieldSourceInterface $s) => x()->eq($s->field('status'), 'draft'));
	}
}

final class ActiveLinkScopeBehavior extends Behavior
{
	public function scope(mixed $user, ScopeContext $scope, array $options): Scope
	{
		return new Scope('active_link', static fn (FieldSourceInterface $s) => x()->eq($s->field('active'), 1));
	}
}
