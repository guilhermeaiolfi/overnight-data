<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query;

use ON\Data\Database\Exception\QueryExecutionException;
use ON\Data\Database\Query\SelectExecutor;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Result\FetchedRow;
use ON\Data\Query\Result\WritableResultHandler;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Database\Database;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;

#[RequiresPhpExtension('pdo_sqlite')]
final class RelationObservationTest extends TestCase
{
	private PDO $pdo;
	private Registry $registry;
	private QueryExecutorInterface $executor;

	protected function setUp(): void
	{
		$this->pdo = new PDO('sqlite::memory:');
		$this->pdo->exec(<<<'SQL'
			CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT);
			CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT, author_id INTEGER);
			CREATE TABLE tags (id INTEGER PRIMARY KEY, label TEXT);
			CREATE TABLE post_tags (link_id INTEGER PRIMARY KEY, post_id INTEGER, tag_id INTEGER, note TEXT);
			INSERT INTO users VALUES (1, 'Ada'), (2, 'Bia'), (3, 'Caio');
			INSERT INTO posts VALUES (10, 'A', 1), (20, 'B', 1), (30, 'C', 2), (40, 'D', 2), (50, 'E', 2);
			INSERT INTO tags VALUES (11, 'php'), (12, 'orm'), (13, 'storage');
			INSERT INTO post_tags VALUES (101, 10, 11, 'a'), (102, 10, 12, 'b'),
				(103, 10, 13, 'c'), (104, 20, 11, 'd'), (105, 20, 13, 'e');
			SQL);
		$this->executor = new SelectExecutor(Database::fromPdo($this->pdo));

		$defs = new Definitions();
		$users = $defs->collection('users')->table('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('authorId');
		$posts = $defs->collection('posts')->table('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('title', 'string');
		$posts->field('authorId', 'int')->column('author_id');
		$posts->hasOne('badge', 'badges')->innerKey('id')->outerKey('postId')->nullable(true);
		$badges = $defs->collection('badges')->primaryKey('id');
		$badges->field('id', 'int');
		$badges->field('postId', 'int')->column('post_id');
		$posts->belongsTo('author', 'users')->innerKey('authorId')->outerKey('id');
		$posts->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('post_tags')->innerKey('postId')->outerKey('tagId');
		$tags = $defs->collection('tags')->table('tags')->primaryKey('id');
		$tags->field('id', 'int');
		$tags->field('name', 'string')->column('label');
		$links = $defs->collection('post_tags')->table('post_tags')->primaryKey('id');
		$links->field('id', 'int')->column('link_id');
		$links->field('postId', 'int')->column('post_id');
		$links->field('tagId', 'int')->column('tag_id');
		$links->field('note', 'string');
		$this->registry = $defs->build();
	}

	public function testRootWritableProjectionFetchesAnImplicitIdentity(): void
	{
		$query = $this->query('posts');
		$query->select($query->title->as('headline'))->where($query->id->eq(10));

		foreach ([10, null] as $id) {
			[$objects, $fetched, $observations] = $this->observe($query, $id);

			self::assertSame(['headline' => 'A'], get_object_vars($objects[0]));
			self::assertSame(['' => ['title' => 'A', 'id' => 10]], $fetched[0]->sources);
			self::assertSame([], $observations);
		}
	}

	/** REL-001, REL-005 */
	public function testHasManyObservesForeignKeysAndFullEmptyOwner(): void
	{
		$query = $this->query('users');
		$query->select($query->name)->orderBy($query->id->asc());
		$query->posts->select('title')->orderBy($query->posts->id->asc());

		[$objects, $fetched, $observations] = $this->observe($query);

		self::assertSame(['name', 'posts'], array_keys(get_object_vars($objects[0])));
		self::assertSame('Ada', $objects[0]->name);
		self::assertSame([['title' => 'A'], ['title' => 'B']], array_map(get_object_vars(...), $objects[0]->posts));
		self::assertSame(['' => ['name' => 'Ada', 'id' => 1]], $fetched[0]->sources);
		self::assertSame([
			['' => ['title' => 'A', 'id' => 10]],
			['' => ['title' => 'B', 'id' => 20]],
		], array_column($fetched[0]->relations['posts'], 'sources'));
		self::assertSame([], $objects[2]->posts);
		self::assertSame(RelationLoadKnowledge::Full, $fetched[2]->coverage['posts']);
		self::assertCount(1, $observations);
		self::assertSame([
			['id' => 10, 'authorId' => 1],
			['id' => 20, 'authorId' => 1],
			['id' => 30, 'authorId' => 2],
			['id' => 40, 'authorId' => 2],
			['id' => 50, 'authorId' => 2],
		], $observations['posts']['rows']);
		self::assertSame($this->slices('authorId', RelationLoadKnowledge::Full, 1, 2, 3), $observations['posts']['slices']);

		[$empty, , $emptyObservations] = $this->observe($query, 3);
		self::assertSame([], $empty[0]->posts);
		self::assertSame([], $emptyObservations['posts']['rows']);
		self::assertSame($this->slices('authorId', RelationLoadKnowledge::Full, 3), $emptyObservations['posts']['slices']);
	}

	public function testJoinedSlicesIncludeOwnersFromEverySeparateBatch(): void
	{
		$this->pdo->exec(<<<'SQL'
			CREATE TABLE badges (id INTEGER PRIMARY KEY, post_id INTEGER);
			WITH RECURSIVE ids(i) AS (VALUES(4) UNION ALL SELECT i+1 FROM ids WHERE i < 101)
				INSERT INTO users SELECT i, 'User' FROM ids;
			INSERT INTO posts VALUES (60, 'Last', 101);
			INSERT INTO badges VALUES (7, 60);
			SQL);
		$query = $this->query('users');
		$query->select('id')->orderBy($query->id->asc());
		$query->posts->select('id')->orderBy($query->posts->id->asc())->badge->select('id');

		[$objects, , $observations] = $this->observe($query);

		self::assertSame(7, $objects[100]->posts[0]->badge->id);
		self::assertSame($this->slices('postId', RelationLoadKnowledge::Full, 10, 20, 30, 40, 50, 60), $observations['badges']['slices']);
	}

	public function testConditionProducesPartialEvidenceEvenWhenNoChildMatches(): void
	{
		$query = $this->query('users');
		$query->select($query->name)->orderBy($query->id->asc());
		$query->posts->select('title')->where($query->posts->id->eq(20));

		[$objects, $fetched, $observations] = $this->observe($query);
		self::assertSame(RelationLoadKnowledge::Partial, $fetched[2]->coverage['posts']);

		self::assertSame([['B'], [], []], array_map(static fn (stdClass $owner) => array_column($owner->posts, 'title'), $objects));
		self::assertSame([['id' => 20, 'authorId' => 1]], $observations['posts']['rows']);
		self::assertSame($this->slices('authorId', RelationLoadKnowledge::Partial, 1, 2, 3), $observations['posts']['slices']);
	}

	public function testHasManyPaginationReportsOnlyThePageForEachOwner(): void
	{
		$query = $this->query('users');
		$query->select($query->name)->orderBy($query->id->asc());
		$query->posts->select('title')->orderBy($query->posts->authorId->asc())->offset(1)->limit(1);

		[$objects, , $observations] = $this->observe($query);

		self::assertSame([['B'], ['D'], []], array_map(static fn (stdClass $owner) => array_column($owner->posts, 'title'), $objects));
		self::assertSame([['id' => 20, 'authorId' => 1], ['id' => 40, 'authorId' => 2]], $observations['posts']['rows']);
		self::assertSame($this->slices('authorId', RelationLoadKnowledge::Partial, 1, 2, 3), $observations['posts']['slices']);
	}

	public function testSeparateBelongsToObservesTheOwnersForeignKey(): void
	{
		$query = $this->query('posts');
		$query->select($query->title);
		$query->author->select('name')->separate();

		[$objects, , $observations] = $this->observe($query, 10);

		self::assertSame(['name' => 'Ada'], get_object_vars($objects[0]->author));
		self::assertSame([['id' => 10, 'authorId' => 1]], $observations['posts']['rows']);
		self::assertSame([['id' => 1]], $observations['users']['rows']);
		self::assertSame([], $observations['users']['slices']);
	}

	/** REL-002 */
	public function testManyToManyRetainsEveryPivotAcrossOwnersWithSharedTargets(): void
	{
		$query = $this->query('posts');
		$query->select($query->title)->where($query->id->lte(30))->orderBy($query->id->asc());
		$query->tags->select('name')->orderBy($query->tags->id->asc());

		[$objects, , $observations] = $this->observe($query);

		self::assertSame([
			['php', 'orm', 'storage'],
			['php', 'storage'],
			[],
		], array_map(static fn (stdClass $owner) => array_column($owner->tags, 'name'), $objects));
		self::assertSame([['id' => 11], ['id' => 12], ['id' => 13]], $observations['tags']['rows']);
		$pivots = array_column($observations['post_tags']['rows'], null, 'id');
		ksort($pivots);
		self::assertSame([
			101 => ['id' => 101, 'postId' => 10, 'tagId' => 11],
			102 => ['id' => 102, 'postId' => 10, 'tagId' => 12],
			103 => ['id' => 103, 'postId' => 10, 'tagId' => 13],
			104 => ['id' => 104, 'postId' => 20, 'tagId' => 11],
			105 => ['id' => 105, 'postId' => 20, 'tagId' => 13],
		], $pivots);
		self::assertSame($this->slices('postId', RelationLoadKnowledge::Full, 10, 20, 30), $observations['post_tags']['slices']);
	}

	public function testManyToManyPaginationPreservesEachOwnersPivotKeys(): void
	{
		$query = $this->query('posts');
		$query->select($query->title)->where($query->id->lte(30))->orderBy($query->id->asc());
		$query->tags->select('name')->offset(1)->limit(1);

		[$objects, , $observations] = $this->observe($query);

		self::assertSame([['orm'], ['storage'], []], array_map(static fn (stdClass $owner) => array_column($owner->tags, 'name'), $objects));
		self::assertSame([
			['id' => 102, 'postId' => 10, 'tagId' => 12],
			['id' => 105, 'postId' => 20, 'tagId' => 13],
		], $observations['post_tags']['rows']);
		self::assertSame($this->slices('postId', RelationLoadKnowledge::Partial, 10, 20, 30), $observations['post_tags']['slices']);
	}

	/** ACL-008 */
	public function testPivotScopeProducesPartialEvidence(): void
	{
		$scope = new Scope('visible_links', static fn ($source) => $source->field('id')->lt(103));
		$scopeSet = (new ScopeSet())->with($this->registry->getCollection('post_tags'), $scope);
		$query = $this->query('posts', ScopeContext::fromSet($scopeSet));
		$query->select($query->title);
		$query->tags->select('name')->orderBy($query->tags->id->asc());

		[$objects, , $observations] = $this->observe($query, 10);

		self::assertSame(['php', 'orm'], array_column($objects[0]->tags, 'name'));
		self::assertSame([101, 102], array_column($observations['post_tags']['rows'], 'id'));
		self::assertSame($this->slices('postId', RelationLoadKnowledge::Partial, 10), $observations['post_tags']['slices']);
	}

	/** REL-004 */
	public function testKnownKeyLoadUsesTheSameBranchAndChecksAnOwnerScope(): void
	{
		$scope = new Scope('visible_owners', static fn ($source) => $source->field('id')->eq(1));
		$scopeSet = (new ScopeSet())->with($this->registry->getCollection('users'), $scope);
		$query = $this->query('users', ScopeContext::fromSet($scopeSet));

		$result = $query->fetchRelationByKey('posts', [1]);

		self::assertSame([10, 20], array_column($result['targets']['rows'], 'id'));
		self::assertSame([], $result['observations']);
		self::assertSame($this->registry->getCollection('posts'), $result['targets']['collection']);
		self::assertSame($this->slices('authorId', RelationLoadKnowledge::Full, 1), $result['targets']['slices']);
		self::assertFalse($query->hasSelectedRelations());

		$this->expectException(AccessDeniedException::class);
		$query->fetchRelationByKey('posts', [2]);
	}

	/** SQL-002 */
	public function testFlatRelatedStarResolvesOnTheExecutionCopy(): void
	{
		$query = $this->query('posts');
		$query->select($query->id->as('postId'), $query->author->all());

		self::assertSame(['postId' => 10, 'id' => 1, 'name' => 'Ada'], $query->fetchOne(10));
		self::assertSame([], $query->getJoins());
		self::assertSame(['postId' => 30, 'id' => 2, 'name' => 'Bia'], $query->fetchOne(30));
	}

	public function testFailedChildQueryDoesNotPublishObservations(): void
	{
		$query = $this->query('users');
		$query->select($query->name);
		$query->posts->select('title');
		$query->posts->tags->select('name');
		$handler = $this->createMock(WritableResultHandler::class);
		$handler->method('prepare')->willReturnCallback(static fn (SelectQuery $query) => $query->projection());
		$handler->expects(self::never())->method('track');

		$this->pdo->exec('DROP TABLE post_tags');
		$this->expectException(QueryExecutionException::class);
		$query->to(stdClass::class)->writable($handler)->fetchAll();
	}

	private function query(string $collection, ?ScopeContext $scope = null): SelectQuery
	{
		return new SelectQuery($this->registry->getCollection($collection), $this->executor, scopeContext: $scope);
	}

	/**
	 * @return array{list<stdClass>, list<FetchedRow>, array<string, array>}
	 */
	private function observe(SelectQuery $query, ?int $id = null): array
	{
		$handler = $this->createMock(WritableResultHandler::class);
		$handler->method('prepare')->willReturnCallback(static fn (SelectQuery $query) => $query->projection());
		$tracked = [];
		$handler->expects(self::once())->method('track')->willReturnCallback(
			static function ($query, $schema, array $fetched, array $observations) use (&$tracked): void {
				$byCollection = [];
				foreach ($observations as $observation) {
					$byCollection[$observation['collection']->getName()] = $observation;
				}
				$tracked = [array_column($fetched, 'object'), $fetched, $byCollection];
			},
		);
		$query->to(stdClass::class)->writable($handler);
		$objects = $id === null ? $query->fetchAll() : [$query->fetchOne($id)];

		self::assertSame($objects, $tracked[0]);

		return $tracked;
	}

	/** @return list<array{fields: list<string>, values: list<int>, coverage: RelationLoadKnowledge}> */
	private function slices(string $field, RelationLoadKnowledge $coverage, int ...$ids): array
	{
		return array_map(
			static fn (int $id): array => ['fields' => [$field], 'values' => [$id], 'coverage' => $coverage],
			$ids,
		);
	}
}
