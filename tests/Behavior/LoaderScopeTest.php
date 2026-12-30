<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use Closure;
use ON\Data\Behavior\BuiltinBehaviors;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\Load;
use ON\Data\Query\Relation\Loader\AbstractLoader;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pdo_sqlite')]
final class LoaderScopeTest extends TestCase
{
	#[TestWith(['fetch'])]
	#[TestWith(['join'])]
	#[TestWith(['exists'])]
	public function testLoaderIntroducedCollectionsReceiveBehaviorAndUserScopes(string $mode): void
	{
		$services = BuiltinBehaviors::resolver();
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id')->policy(AllowAllPolicy::class);
		$users->field('id', 'int');
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('userId')->metadata('query.loader', CategorizedPosts::class);
		$posts = $definitions->collection('posts')->primaryKey('id')->policy(AllowAllPolicy::class);
		$posts->field('id', 'int');
		$posts->field('userId', 'int');
		$posts->field('categoryId', 'int');
		$categories = $definitions->collection('categories')->primaryKey('id')->policy(CategoryPolicy::class);
		$categories->field('id', 'int');
		$categories->field('tenant', 'int');
		$definitions->use(SoftDeletes::class, only: ['categories']);
		$registry = $definitions->build($services);

		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, userId INTEGER, categoryId INTEGER)');
		$db->sql('CREATE TABLE categories (id INTEGER PRIMARY KEY, tenant INTEGER, deleted_at TEXT)');
		$db->sql('INSERT INTO users VALUES (1), (2), (3)');
		$db->sql('INSERT INTO posts VALUES (10, 1, 11), (20, 2, 12), (30, 3, 13)');
		$db->sql("INSERT INTO categories VALUES (11, 1, NULL), (12, 1, '2026-01-01'), (13, 2, NULL)");
		$runtime = DataRuntime::fromDatabase($db, services: $services);
		foreach ([1 => 1, 2 => 3] as $tenant => $visible) {
			$query = $runtime->forUser($tenant)->query($registry->getCollection('users'))->select('id');
			$query->orderBy($query->id->asc());
			if ($mode === 'fetch') {
				$query->posts->select('id');
				$rows = $query->fetchAll();
				self::assertCount(3, $rows);
				self::assertSame([$visible * 10], array_column(array_merge(...array_column($rows, 'posts')), 'id'));

				continue;
			}
			$query->where($mode === 'join' ? $query->posts->id->gt(0) : x()->exists($query->relatedQuery($query->posts)));
			self::assertSame([['id' => $visible]], $query->fetchAll());
		}
	}
}

final class CategorizedPosts extends AbstractLoader
{
	protected function query(RelationRef $relation): SelectQuery
	{
		$posts = $this->newQuery($relation);
		$this->joinCategories($posts);

		return $posts;
	}

	public function fetch(Load $load): ?Closure
	{
		return $this->fetchMany($load, $this->query($load->getSelection()));
	}

	public function join(RelationRef $relation): QuerySourceInterface
	{
		$posts = $this->joinByKeys($relation);
		$this->joinCategories($posts);

		return $posts;
	}

	private function joinCategories(QuerySourceInterface $posts): void
	{
		$collection = $posts->getCollection()->getRegistry()->getCollection('categories');
		$categories = $posts->getQuery()->join($collection, source: $posts);
		$categories->on($categories->field('id')->eq($posts->field('categoryId')));
	}
}

final class CategoryPolicy extends AbstractPolicy
{
	public function before(OperationContext $context): ?bool
	{
		return true;
	}

	public function scope(mixed $user, ScopeContext $scope): Scope
	{
		return new Scope('tenant', static fn ($row) => $row->field('tenant')->eq($user));
	}
}
