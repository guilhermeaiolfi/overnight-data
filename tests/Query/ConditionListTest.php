<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query;

use InvalidArgumentException;
use ON\Data\Database\Query\SelectExecutor;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\Query\Condition\ConditionItem;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\JoinType;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Database\Query\Tag\TagSet;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

final class ConditionListTest extends TestCase
{
	public function testDotNamespacedBuiltInConditionTagValues(): void
	{
		self::assertSame('on.user', ConditionTag::USER->value);
		self::assertSame('scope', ConditionTag::SCOPE->value);
		self::assertSame('policy', ConditionTag::POLICY->value);
		self::assertSame('on.correlation', ConditionTag::CORRELATION->value);
		self::assertSame('on.identity', ConditionTag::IDENTITY->value);
	}

	public function testWhereAddsUserTaggedConditions(): void
	{
		$query = $this->query();
		$first = x()->eq($query->id, 1);
		$second = x()->eq($query->name, 'Ada');

		$query->where($first, $second);

		self::assertSame([$first, $second], $query->getConditions());
		self::assertCount(2, $query->getConditionList()->getByTag(ConditionTag::USER));
		self::assertSame([], $query->getConditionList()->getByTag(ConditionTag::CORRELATION));
	}

	public function testReplaceByTagSwapsOnlyMatchingTag(): void
	{
		$query = $this->query();
		$user = x()->eq($query->name, 'Ada');
		$firstCorrelation = x()->in($query->id, [1, 2]);
		$secondCorrelation = x()->in($query->id, [3, 4]);

		$query->where($user);
		$query->getConditionList()->replaceByTag(ConditionTag::CORRELATION, $firstCorrelation);
		$query->getConditionList()->replaceByTag(ConditionTag::CORRELATION, $secondCorrelation);

		self::assertSame([$user, $secondCorrelation], $query->getConditions());
		self::assertSame([$user], $query->getConditionList()->getByTag(ConditionTag::USER));
		self::assertSame([$secondCorrelation], $query->getConditionList()->getByTag(ConditionTag::CORRELATION));
	}

	public function testCopyPreservesConditionTags(): void
	{
		$query = $this->query();
		$query->where(x()->eq($query->name, 'Ada'));
		$query->getConditionList()->replaceByTag(
			ConditionTag::CORRELATION,
			x()->in($query->id, [1]),
		);

		$copy = $query->copy();

		self::assertCount(1, $copy->getConditionList()->getByTag(ConditionTag::USER));
		self::assertCount(1, $copy->getConditionList()->getByTag(ConditionTag::CORRELATION));
		self::assertNotSame(
			$query->getConditionList()->getByTag(ConditionTag::USER)[0],
			$copy->getConditionList()->getByTag(ConditionTag::USER)[0],
		);
	}

	public function testHierarchicalMultiTagsMetadataWildcardsPrefixAndAllTagOperations(): void
	{
		$query = $this->query();
		$softDelete = x()->isNull($query->name);
		$tenant = x()->eq($query->id, 10);
		$facet = x()->eq($query->name, 'Ada');
		$defaultScope = x()->eq($query->id, 99);

		$list = $query->getConditionList();
		$list->add($softDelete, [ConditionTag::SCOPE, 'scope.on.soft_delete'], ['source' => 'SoftDelete']);
		$list->add($tenant, [ConditionTag::POLICY, 'policy.app.tenant', 'audit.required'], ['tenant' => 10]);
		$list->add($facet, ['restapi.request.filter', 'facet:name']);
		$list->replaceByPrefix('scope.custom', $defaultScope);

		self::assertTrue($list->hasTag('scope.on.soft_delete'));
		self::assertTrue($list->hasTag('scope.*'));
		self::assertTrue($list->hasPrefix('restapi.request'));
		self::assertFalse($list->hasPrefix('restapi.req'));

		$tenantItems = $list->getItemsByTag('policy.app.tenant');
		self::assertCount(1, $tenantItems);
		self::assertSame(['policy', 'policy.app.tenant', 'audit.required'], $tenantItems[0]->getTags());
		self::assertSame(10, $tenantItems[0]->getMetaValue('tenant'));
		self::assertTrue($tenantItems[0]->hasMeta('tenant'));

		$retagged = $tenantItems[0]->withAddedTags('compliance')->withAddedMeta(['audited' => true]);
		self::assertSame(['policy', 'policy.app.tenant', 'audit.required', 'compliance'], $retagged->getTags());
		self::assertSame(['tenant' => 10, 'audited' => true], $retagged->getMeta());

		// replaceByPrefix replaces only matching subtree.
		$replacementScope = x()->eq($query->id, 100);
		$list->replaceByPrefix('scope.custom', $replacementScope);
		self::assertSame([$replacementScope], $list->getByPrefix('scope.custom'));
		self::assertSame([$softDelete], $list->getByTag('scope.on.soft_delete'));

		// removeByAllTags drops only items matching every tag.
		$list->removeByAllTags('policy.app.tenant', 'missing.tag');
		self::assertCount(1, $list->getByTag('policy.app.tenant'));

		$list->removeByPrefix('restapi.request');
		self::assertFalse($list->hasTag('facet:name'));

		$list->removeWhere(static fn (ConditionItem $item): bool => $item->hasMeta('source'));
		self::assertFalse($list->hasTag('scope.on.soft_delete'));
	}

	public function testWithConditionTagsComposesNestedFramesPreservesMetaAndPopsOnException(): void
	{
		$query = $this->query();
		$first = x()->eq($query->id, 1);
		$nested = x()->eq($query->name, 'Ada');
		$after = x()->eq($query->id, 2);

		$query->withConditionTags('restapi.request', function (SelectQuery $q) use ($first, $nested): void {
			$q->where($first);
			$q->withConditionTags('facet:name', function (SelectQuery $q) use ($nested): void {
				$q->where($nested);
			}, ['facet' => 'name']);
		}, ['origin' => 'http']);

		$query->where($after);

		$items = $query->getConditionList()->getItems();
		self::assertCount(3, $items);
		self::assertSame(['restapi.request'], $items[0]->getTags());
		self::assertSame(['origin' => 'http'], $items[0]->getMeta());
		self::assertSame(['restapi.request', 'facet:name'], $items[1]->getTags());
		self::assertSame(['origin' => 'http', 'facet' => 'name'], $items[1]->getMeta());
		self::assertSame(['on.user'], $items[2]->getTags());

		// Exception must still pop active tags so subsequent where() defaults to on.user.
		try {
			$query->withConditionTags('policy.app.tenant', static function (): never {
				throw new RuntimeException('boom');
			});
			self::fail('Expected RuntimeException');
		} catch (RuntimeException) {
		}

		$fallback = x()->eq($query->id, 3);
		$query->where($fallback);
		self::assertSame(['on.user'], $query->getConditionList()->getItems()[3]->getTags());
	}

	public function testCopyRelationRefSeparateLoaderAndJoinPreserveAndFilterTags(): void
	{
		$registry = $this->makeRegistry();
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT)');
		$harness->exec("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		$harness->exec("INSERT INTO posts (id, user_id, title) VALUES (10, 1, 'Post')");

		$innerExecutor = new SelectExecutor($harness->sql);
		$executor = new class ($innerExecutor) implements QueryExecutorInterface {
			/** @var list<SelectQuery> */
			public array $queries = [];

			public function __construct(
				private readonly SelectExecutor $inner,
			) {
			}

			public function fetchAll(SelectQuery $query): array
			{
				$this->queries[] = $query->copy();

				return $this->inner->fetchAll($query);
			}

			public function fetchOne(SelectQuery $query): ?array
			{
				return $this->inner->fetchOne($query);
			}

			public function iterate(SelectQuery $query): iterable
			{
				return $this->inner->iterate($query);
			}
		};

		$users = new SelectQuery($registry->getCollection('users'), $executor);
		$users->withConditionTags('policy.app.tenant', function (SelectQuery $q): void {
			$q->where($q->id->eq(1));
		}, ['tenant' => 1]);
		$users->posts->separate()
			->whereTagged('scope.on.soft_delete', $users->posts->title->eq('Post'))
			->whereTagged('restapi.request.filter', $users->posts->id->eq(10));

		// RelationRef copy + rebind preserves tags and metadata.
		$copy = $users->copy();
		$copiedRel = $copy->relation('posts');
		self::assertTrue($copiedRel->hasConditionPrefix('scope.on'));
		self::assertTrue($copiedRel->hasConditionTag('restapi.request.*'));
		$copiedRel->withoutConditionPrefix('restapi.request');
		self::assertFalse($copiedRel->hasConditionTag('restapi.request.*'));
		self::assertCount(1, $copiedRel->getConditions());

		// Separate loader propagates tagged RelationRef conditions to the child query.
		$users->fetchAll();
		self::assertCount(2, $executor->queries);
		$childQuery = $executor->queries[1];
		self::assertTrue($childQuery->hasConditionTag('scope.on.soft_delete'));
		self::assertTrue($childQuery->hasConditionTag('restapi.request.filter'));
		self::assertTrue($childQuery->hasConditionTag('on.correlation'));

		// Join supports tagged ON predicates preserved across copy/rebind.
		$joinQuery = new SelectQuery($registry->getCollection('users'));
		$postsJoin = $joinQuery->join($registry->getCollection('posts'), JoinType::LEFT);
		$postsJoin->onTagged('scope.app.published', $postsJoin->title->eq('Post'));
		self::assertTrue($postsJoin->hasConditionTag('scope.app.published'));
		$copiedJoinQuery = $joinQuery->copy();
		self::assertTrue($copiedJoinQuery->getJoins()[0]->hasConditionTag('scope.*'));
		$copiedJoinQuery->getJoins()[0]->withoutConditionPrefix('scope');
		self::assertSame([], $copiedJoinQuery->getJoins()[0]->getConditions());
	}

	public function testV2WriteCommandsPreserveAndFilterConditionTags(): void
	{
		$posts = $this->makeRegistry()->getCollection('posts');
		$update = ChangeSet::update($posts)->set('title', 'Updated');
		$update->where($update->field('user_id')->eq(1), 'policy.app.tenant');
		$updateCommand = Command::fromChangeSet($update);
		$updateCommand->where($updateCommand->field('title')->eq('Post'), 'scope.on.soft_delete');
		$conditions = $updateCommand->getConditions();
		self::assertTrue($conditions->hasTag('policy.app.tenant'));
		self::assertTrue($conditions->hasPrefix('scope.on'));
		$conditions->removeByPrefix('scope');
		self::assertCount(1, $conditions->getAll());

		$delete = ChangeSet::delete($posts);
		$delete->where($delete->field('user_id')->eq(1), 'policy.app.tenant');
		$conditions = Command::fromChangeSet($delete)->getConditions();
		self::assertTrue($conditions->hasTag('policy.*'));
		$conditions->removeByTag('policy.*');
		self::assertSame([], $conditions->getAll());
	}

	public function testLogicalQueryKeepsDotOnlyPrefixSemanticsAndValidatesSharedTagSet(): void
	{
		$query = $this->query();
		$sharedTagSet = TagSet::of(['policy:tenant', 'facet:name']);
		$query->whereTagged($sharedTagSet, x()->eq($query->id, 1));
		$query->whereTagged('policy.app.tenant', x()->eq($query->name, 'Ada'));

		$items = $query->getConditionList()->getItems();
		self::assertSame($sharedTagSet, $items[0]->getTagSet());
		self::assertFalse($items[0]->hasAllTags());

		// Wildcards match colon tags; logical prefix checks match dot boundaries only.
		self::assertTrue($query->hasConditionTag('policy:tenant'));
		self::assertTrue($query->hasConditionTag('policy:*'));
		self::assertFalse($query->hasConditionPrefix('facet'));
		self::assertTrue($query->hasConditionPrefix(ConditionTag::POLICY));
		self::assertCount(1, $query->getConditionList()->getItemsByPrefix(ConditionTag::POLICY));
		self::assertSame(['policy.app.tenant'], $query->getConditionList()->getItemsByPrefix(ConditionTag::POLICY)[0]->getTags());

		// Removing prefix 'policy' removes only policy.app.tenant, leaving policy:tenant intact.
		$query->withoutConditionPrefix(ConditionTag::POLICY);
		self::assertCount(1, $query->getConditions());
		self::assertTrue($query->hasConditionTag('policy:tenant'));
		self::assertFalse($query->hasConditionPrefix(ConditionTag::POLICY));

		// replaceByPrefix replaces dot-delimited policy entries while keeping colon-delimited policy:tenant.
		$replacement = x()->eq($query->id, 99);
		$query->getConditionList()->replaceByPrefix(ConditionTag::POLICY, $replacement);
		self::assertCount(2, $query->getConditions());
		self::assertTrue($query->hasConditionTag('policy:tenant'));
		self::assertSame([$replacement], $query->getConditionList()->getByPrefix(ConditionTag::POLICY));

		// Removing tag prefix on a ConditionItem also uses dot-only boundaries.
		$mixed = new ConditionItem(x()->eq($query->id, 2), ['policy:tenant', 'policy.app']);
		$kept = $mixed->withoutTagPrefix(ConditionTag::POLICY);
		self::assertNotNull($kept);
		self::assertSame(['policy:tenant'], $kept->getTags());

		// Empty dot segments inside a prebuilt ON\Database TagSet are rejected at the logical query boundary.
		$this->expectException(InvalidArgumentException::class);
		$query->whereTagged(TagSet::of('scope..broken'), x()->eq($query->id, 3));
	}

	private function query(): SelectQuery
	{
		return new SelectQuery($this->makeRegistry()->getCollection('users'));
	}

	private function makeRegistry(): Registry
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->primaryKey('id');
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->end();

		$posts = $definitions->collection('posts');
		$posts->field('id', 'int');
		$posts->field('user_id', 'int');
		$posts->field('title', 'string');
		$posts->primaryKey('id');
		$registry = $definitions->build();

		return $registry;
	}
}
