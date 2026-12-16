<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query;

use ON\Data\Database\ConnectionConfig;
use ON\Data\Database\Pdo\PdoConnection;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Database\Sql\SqlQueryExecutor;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\Query\Condition\ConditionItem;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\JoinType;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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

	public function testCopyRelationRefSeparateLoaderJoinAndCommandsPreserveAndFilterTags(): void
	{
		$registry = $this->makeRegistry();
		$connection = PdoConnection::connect(new ConnectionConfig('sqlite::memory:'));
		$connection->execute('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$connection->execute('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT)');
		$connection->execute("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		$connection->execute("INSERT INTO posts (id, user_id, title) VALUES (10, 1, 'Post')");

		$innerExecutor = new SqlQueryExecutor($connection, ConversionGateway::createDefault());
		$executor = new class ($innerExecutor) implements QueryExecutorInterface {
			/** @var list<SelectQuery> */
			public array $queries = [];

			public function __construct(
				private readonly SqlQueryExecutor $inner,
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

		// ConditionalRowCommand (UpdateCommand & DeleteCommand) share the same ConditionTaggableTrait API.
		$postsCollection = $registry->getCollection('posts');
		$update = new UpdateCommand($postsCollection, ['id' => 10], ['title' => 'Updated']);
		$update->whereTagged('policy.app.tenant', $update->user_id->eq(1));
		$update->withConditionTags(['scope.on.soft_delete'], static function (UpdateCommand $cmd): void {
			$cmd->where($cmd->title->eq('Post'));
		}, ['guard' => true]);

		self::assertTrue($update->hasConditionTag('policy.app.tenant'));
		self::assertTrue($update->hasConditionPrefix('scope.on'));
		$update->withoutConditionPrefix('scope');
		self::assertCount(1, $update->getConditions());

		$delete = new DeleteCommand($postsCollection, ['id' => 10]);
		$delete->whereTagged('policy.app.tenant', $delete->user_id->eq(1));
		self::assertTrue($delete->hasConditionTag('policy.*'));
		$delete->withoutConditionTag('policy.*');
		self::assertSame([], $delete->getConditions());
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
