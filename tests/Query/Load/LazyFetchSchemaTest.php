<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query\Load;

use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Query\SelectQuery;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Support\StubQueryRowProjector;

/**
 * Plain reads without a primary key must not compile RepresentationSchema
 * (compiler calls getPrimaryKey()).
 */
final class LazyFetchSchemaTest extends TestCase
{
	public function testPlainReadWithoutPrimaryKeyReachesExecutor(): void
	{
		$definitions = new Definitions();
		$definitions->collection('logs')
			->field('message', 'string')->end();
		$registry = $definitions->build();

		$executor = new class () implements QueryExecutorInterface {
			public bool $called = false;

			public function fetchAll(SelectQuery $query): array
			{
				$this->called = true;

				return [StubQueryRowProjector::project($query, ['message' => 'ok'])];
			}

			public function fetchOne(SelectQuery $query): ?array
			{
				$this->called = true;

				return StubQueryRowProjector::project($query, ['message' => 'ok']);
			}

			public function iterate(SelectQuery $query): iterable
			{
				yield from $this->fetchAll($query);
			}
		};

		$query = new SelectQuery($registry->getCollection('logs'), $executor);
		$query->select($query->message);

		self::assertSame([['message' => 'ok']], $query->fetchAll());
		self::assertTrue($executor->called);
		self::assertNull($query->getFetchSchema());

		$aliased = new SelectQuery($registry->getCollection('logs'), $executor);
		$aliased->select($aliased->message->as('msg'));

		self::assertFalse($aliased->needsRowAssemble());
		self::assertSame([['msg' => 'ok']], $aliased->fetchAll());
		self::assertNull($aliased->getFetchSchema());
	}

	public function testRelationLoadStillCompilesFetchSchema(): void
	{
		$definitions = new Definitions();
		$definitions->collection('authors')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('author_id', 'int')->end()
			->field('title', 'string')->end();
		$definitions->getCollection('posts')
			->belongsTo('author', 'authors')
			->innerKey('author_id')
			->outerKey('id');
		$registry = $definitions->build();

		$executor = new class () implements QueryExecutorInterface {
			public function fetchAll(SelectQuery $query): array
			{
				return [];
			}

			public function fetchOne(SelectQuery $query): ?array
			{
				return null;
			}

			public function iterate(SelectQuery $query): iterable
			{
				return [];
			}
		};

		$query = new SelectQuery($registry->getCollection('posts'), $executor);
		$query->select($query->id);
		$query->author->select($query->author->name)->separate();
		$query->fetchAll();

		self::assertNotNull($query->getFetchSchema());
	}
}
