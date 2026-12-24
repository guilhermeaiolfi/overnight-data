<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query\Load;

use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Query\Relation\Loader\BelongsToLoader;
use ON\Data\Query\Relation\Loader\HasManyLoader;
use ON\Data\Query\SelectQuery;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;
use Tests\ON\Data\Support\StubQueryRowProjector;

final class FetchSchemaPhase1Test extends TestCase
{
	public function testReadFetchCompilesSchemaBeforeResults(): void
	{
		$users = new SelectQuery(
			$this->makeRegistry()->getCollection('users'),
			new FetchSchemaPhase1Executor(),
		);

		$users->select($users->id, $users->name);
		$users->posts
			->select(
				$users->posts->id,
				$users->posts->author->name->as('authorName'),
			)
			->separate();

		self::assertNull($users->getFetchSchema());

		$rows = $users->fetchAll();
		$schema = $users->getFetchSchema();

		self::assertNotNull($schema);
		self::assertTrue($schema->hasField('id'));
		self::assertTrue($schema->hasRelation('posts'));
		self::assertTrue($schema->getRelation('posts')->getRelatedSchema()->hasField('authorName'));
		self::assertSame(['author'], $schema->getRelation('posts')->getRelatedSchema()->getField('authorName')->getSourcePath());
		self::assertSame('Ana', $rows[0]['posts'][0]['authorName']);
	}

	public function testWritablePrepareReusesPlaceSchemaOnFetch(): void
	{
		$session = SqliteMemoryHarness::create()->database->session();
		$users = new SelectQuery(
			$this->makeRegistry()->getCollection('users'),
			new FetchSchemaPhase1Executor(),
		);

		$users->select($users->id, $users->name);
		$users->posts
			->select(
				$users->posts->id,
				$users->posts->author->name->as('authorName'),
			)
			->separate();

		$users->to(stdClass::class)->writable($session);
		$user = $users->fetchOne();
		$schema = $users->getFetchSchema();

		self::assertInstanceOf(stdClass::class, $user);
		self::assertNotNull($schema);
		self::assertTrue($schema->getRelation('posts')->getRelatedSchema()->hasField('authorName'));
	}

	private function makeRegistry(): Registry
	{
		$definitions = new Definitions();

		$authors = $definitions->collection('authors');
		$authors->field('id', 'int');
		$authors->field('name', 'string');
		$authors->primaryKey('id');

		$posts = $definitions->collection('posts');
		$posts->field('id', 'int');
		$posts->field('userId', 'int');
		$posts->field('authorId', 'int');
		$posts->field('title', 'string');
		$posts->primaryKey('id');
		$posts->belongsTo('author', 'authors')
			->innerKey('authorId')
			->outerKey('id')
			->metadata('query.loader', BelongsToLoader::class)
			->end();

		$users = $definitions->collection('users');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->primaryKey('id');
		$users->hasMany('posts', 'posts')
			->innerKey('id')
			->outerKey('userId')
			->metadata('query.loader', HasManyLoader::class)
			->end();
		$registry = $definitions->build();

		return $registry;
	}
}

final class FetchSchemaPhase1Executor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		return match ($query->getCollection()->getName()) {
			'users' => [StubQueryRowProjector::project($query, [
				'id' => 1,
				'name' => 'Ada',
			])],
			'posts' => [StubQueryRowProjector::project($query, [
				'id' => 10,
				'userId' => 1,
				'authorId' => 7,
				'title' => 'Hello',
				'author.id' => 7,
				'author.name' => 'Ana',
			])],
			'authors' => [StubQueryRowProjector::project($query, [
				'id' => 7,
				'name' => 'Ana',
			])],
			default => [],
		};
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		$rows = $this->fetchAll($query);

		return $rows[0] ?? null;
	}

	public function iterate(SelectQuery $query): iterable
	{
		return $this->fetchAll($query);
	}
}
