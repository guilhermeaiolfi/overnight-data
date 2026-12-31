<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query;

use ON\Data\Database\Exception\QueryExecutionException;
use ON\Data\Database\Query\SelectExecutor;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RelationCoverage;
use ON\Database\Database;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Fixture\IntStatusEnum;

#[RequiresPhpExtension('pdo_sqlite')]
final class RelationCoverageTest extends TestCase
{
	private PDO $pdo;
	private Registry $registry;
	private QueryExecutorInterface $executor;
	private Session $session;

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
		$db = Database::fromPdo($this->pdo);
		$this->executor = new SelectExecutor($db);
		$this->session = DataRuntime::fromDatabase($db)->session();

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

	#[TestWith(['int', 'integer', [1, 2]])]
	#[TestWith([IntStatusEnum::class, 'int', [1, 0]])]
	#[TestWith(['bool', 'boolean', [true, false]])]
	#[TestWith(['float', 'double', [1.5, 2.5]])]
	#[TestWith(['bigint', 'string', ['1', '2']])]
	#[TestWith(['string', 'string', ['1', '01']])]
	public function testCompatibleKeysAgreeOnLoadedMembersAndFullCoverage(string $source, string $target, array $values): void
	{
		$column = is_string($values[0]) ? 'TEXT' : 'NUMERIC';
		$this->pdo->exec("ALTER TABLE users ADD COLUMN code {$column}; ALTER TABLE posts ADD COLUMN owner_code {$column}");
		foreach ($values as $index => $value) {
			$key = is_bool($value) ? (int) $value : $value;
			$this->pdo->prepare('UPDATE users SET code = ? WHERE id = ?')->execute([$key, $index + 1]);
			$this->pdo->prepare('UPDATE posts SET owner_code = ? WHERE id = ?')->execute([$key, 10 * ($index + 1)]);
		}
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()->field('code', $source)->end();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('owner', $target)->column('owner_code');
		$users->hasMany('posts', 'posts')->innerKey('code')->outerKey('owner');
		$user = $definitions->build()->getCollection('users');

		$query = new SelectQuery($user, $this->executor);
		$query->select('id')->where(x()->exists($query->relatedQuery($query->posts)));
		$query->posts->select('id', 'owner')->separate();
		$owners = $this->fetch($query);
		self::assertEqualsCanonicalizing([1, 2], array_column($owners, 'id'));
		$records = $this->session->representations;
		foreach ($owners as $dto) {
			self::assertSame([10 * $dto->id], array_column($dto->posts, 'id'));
			self::assertSame($values[$dto->id - 1], $dto->posts[0]->owner);
			$result = $this->session->navigate($user->getRelation('posts'), $records->getRecord($dto));
			self::assertSame([$records->getRecord($dto->posts[0])], $result['members']);
			self::assertSame(RelationCoverage::Full, $result['coverage']);
		}
	}

	public function testRootWritableProjectionFetchesAnImplicitIdentity(): void
	{
		$query = $this->query('posts');
		$query->select($query->title->as('headline'))->where($query->id->eq(10));

		foreach ([10, null] as $id) {
			$objects = $this->fetch($query, $id);

			self::assertSame(['headline' => 'A'], get_object_vars($objects[0]));
			$post = $this->session->representations->getRecord($objects[0]);
			self::assertSame(10, $post->get('id'));
			self::assertSame('A', $post->get('title'));
		}
	}

	/** REL-001, REL-005 */
	public function testHasManyLoadsForeignKeysAndFullEmptyOwner(): void
	{
		$query = $this->query('users');
		$query->select($query->name)->orderBy($query->id->asc());
		$query->posts->select('title')->orderBy($query->posts->id->asc());

		$objects = $this->fetch($query);

		self::assertSame(['name', 'posts'], array_keys(get_object_vars($objects[0])));
		self::assertSame('Ada', $objects[0]->name);
		self::assertSame([['title' => 'A'], ['title' => 'B']], array_map(get_object_vars(...), $objects[0]->posts));
		self::assertSame(1, $this->session->representations->getRecord($objects[0])->get('id'));
		self::assertSame([], $objects[2]->posts);
		self::assertSame(RelationCoverage::Full, $this->session->representations->getRepresentation($objects[2])->getRelation('posts')->getCoverage());
		self::assertSame([10 => 1, 20 => 1, 30 => 2, 40 => 2, 50 => 2], array_column($this->rows('posts'), 'authorId', 'id'));
		$this->assertCoverage('posts', 'authorId', RelationCoverage::Full, 1, 2, 3);

		$empty = $this->fetch($query, 3);
		self::assertSame([], $empty[0]->posts);
		$this->assertCoverage('posts', 'authorId', RelationCoverage::Full, 3);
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

		$objects = $this->fetch($query);

		self::assertSame(7, $objects[100]->posts[0]->badge->id);
		$this->assertCoverage('badges', 'postId', RelationCoverage::Full, 10, 20, 30, 40, 50, 60);
	}

	public function testConditionProducesPartialCoverageEvenWhenNoChildMatches(): void
	{
		$query = $this->query('users');
		$query->select($query->name)->orderBy($query->id->asc());
		$query->posts->select('title')->where($query->posts->id->eq(20));

		$objects = $this->fetch($query);
		self::assertSame(RelationCoverage::Partial, $this->session->representations->getRepresentation($objects[2])->getRelation('posts')->getCoverage());

		self::assertSame([['B'], [], []], array_map(static fn (stdClass $owner) => array_column($owner->posts, 'title'), $objects));
		self::assertSame([20 => 1], array_column($this->rows('posts'), 'authorId', 'id'));
		$this->assertCoverage('posts', 'authorId', RelationCoverage::Partial, 1, 2, 3);
	}

	public function testHasManyPaginationReportsOnlyThePageForEachOwner(): void
	{
		$query = $this->query('users');
		$query->select($query->name)->orderBy($query->id->asc());
		$query->posts->select('title')->orderBy($query->posts->authorId->asc())->offset(1)->limit(1);

		$objects = $this->fetch($query);

		self::assertSame([['B'], ['D'], []], array_map(static fn (stdClass $owner) => array_column($owner->posts, 'title'), $objects));
		self::assertSame([20 => 1, 40 => 2], array_column($this->rows('posts'), 'authorId', 'id'));
		$this->assertCoverage('posts', 'authorId', RelationCoverage::Partial, 1, 2, 3);
	}

	public function testSeparateBelongsToLoadsTheOwnersForeignKey(): void
	{
		$query = $this->query('posts');
		$query->select($query->title);
		$query->author->select('name')->separate();

		$objects = $this->fetch($query, 10);

		self::assertSame(['name' => 'Ada'], get_object_vars($objects[0]->author));
		self::assertSame([10 => 1], array_column($this->rows('posts'), 'authorId', 'id'));
		self::assertSame([1], array_column($this->rows('users'), 'id'));
	}

	/** REL-002 */
	public function testManyToManyRetainsEveryPivotAcrossOwnersWithSharedTargets(): void
	{
		$query = $this->query('posts');
		$query->select($query->title)->where($query->id->lte(30))->orderBy($query->id->asc());
		$query->tags->select('name')->orderBy($query->tags->id->asc());

		$objects = $this->fetch($query);

		self::assertSame([
			['php', 'orm', 'storage'],
			['php', 'storage'],
			[],
		], array_map(static fn (stdClass $owner) => array_column($owner->tags, 'name'), $objects));
		self::assertSame([11, 12, 13], array_column($this->rows('tags'), 'id'));
		$pivots = array_column($this->rows('post_tags'), null, 'id');
		ksort($pivots);
		self::assertSame([
			101 => ['id' => 101, 'postId' => 10, 'tagId' => 11],
			102 => ['id' => 102, 'postId' => 10, 'tagId' => 12],
			103 => ['id' => 103, 'postId' => 10, 'tagId' => 13],
			104 => ['id' => 104, 'postId' => 20, 'tagId' => 11],
			105 => ['id' => 105, 'postId' => 20, 'tagId' => 13],
		], $pivots);
		$this->assertCoverage('post_tags', 'postId', RelationCoverage::Full, 10, 20, 30);
	}

	public function testManyToManyPaginationPreservesEachOwnersPivotKeys(): void
	{
		$query = $this->query('posts');
		$query->select($query->title)->where($query->id->lte(30))->orderBy($query->id->asc());
		$query->tags->select('name')->offset(1)->limit(1);

		$objects = $this->fetch($query);

		self::assertSame([['orm'], ['storage'], []], array_map(static fn (stdClass $owner) => array_column($owner->tags, 'name'), $objects));
		self::assertSame([
			['id' => 102, 'postId' => 10, 'tagId' => 12],
			['id' => 105, 'postId' => 20, 'tagId' => 13],
		], $this->rows('post_tags'));
		$this->assertCoverage('post_tags', 'postId', RelationCoverage::Partial, 10, 20, 30);
	}

	/** ACL-008 */
	public function testPivotScopeProducesPartialCoverage(): void
	{
		$scope = new Scope('visible_links', static fn ($source) => $source->field('id')->lt(103));
		$scopeSet = (new ScopeSet())->with($this->registry->getCollection('post_tags'), $scope);
		$query = $this->query('posts', ScopeContext::fromSet($scopeSet));
		$query->select($query->title);
		$query->tags->select('name')->orderBy($query->tags->id->asc());

		$objects = $this->fetch($query, 10);

		self::assertSame(['php', 'orm'], array_column($objects[0]->tags, 'name'));
		self::assertSame([101, 102], array_column($this->rows('post_tags'), 'id'));
		$this->assertCoverage('post_tags', 'postId', RelationCoverage::Partial, 10);
	}

	/** REL-004 */
	public function testKnownKeyLoadUsesTheSameBranchAndChecksAnOwnerScope(): void
	{
		$scope = new Scope('visible_owners', static fn ($source) => $source->field('id')->eq(1));
		$scopeSet = (new ScopeSet())->with($this->registry->getCollection('users'), $scope);
		$query = $this->query('users', ScopeContext::fromSet($scopeSet));

		$result = $query->fetchRelationByKey('posts', [1]);
		$binding = $result['binding'];

		self::assertSame([10, 20], array_map(static fn (Record $post) => $post->get('id'), $binding->getMembers()));
		self::assertSame($this->registry->getCollection('posts'), $binding->getMembers()[0]->collection);
		self::assertSame(RelationCoverage::Full, $binding->getCoverage());
		self::assertFalse($query->hasSelectedRelations());

		$this->expectException(AccessDeniedException::class);
		$query->fetchRelationByKey('posts', [2]);
	}

	public function testFilteredAuthorDoesNotHideTheManagedFlatSource(): void
	{
		$query = $this->query('posts');
		$query->select('id', $query->author->name->as('authorName'));
		$query->author->select('id')->where($query->author->id->eq(999));

		[$post] = $this->fetch($query, 10);
		self::assertSame('Ada', $post->authorName);
		self::assertNull($post->author);
		$view = $this->session->representations->getRepresentation($post);
		$author = $this->session->recordStore->find($this->registry->getCollection('users')->getKey(1));
		self::assertNotNull($author);
		self::assertSame($author, $view->getSourceFor('authorName'));
		self::assertSame(RelationCoverage::Partial, $view->getRelation('author')->getCoverage());
		self::assertSame([], $view->getRelation('author')->getMembers());
	}

	public function testFlatSourceRespectsTheAuthorScopeWhenTheNestedSelectionIsFiltered(): void
	{
		$scope = new Scope('visible_authors', static fn ($source) => $source->field('id')->gt(1));
		$scopes = (new ScopeSet())->with($this->registry->getCollection('users'), $scope);
		$query = $this->query('posts', ScopeContext::fromSet($scopes));
		$query->select('id', $query->author->name->as('authorName'), $query->author->name->lower()->as('lowerName'));
		$query->author->select('id')->where($query->author->id->eq(1));

		self::assertSame(['id' => 10, 'authorName' => null, 'lowerName' => null, 'author' => null], $query->fetchOne(10));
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

	public function testRepeatedReadsSkipNullRootIdentitiesWithoutPublishingRecords(): void
	{
		// A nullable source such as a view can return NULL for the declared identity.
		$this->pdo->exec('DROP TABLE users; CREATE TABLE users (id INTEGER); INSERT INTO users VALUES (NULL)');
		$query = $this->query('users')->select('id');
		$query->posts->select('id', 'authorId')->separate();

		for ($attempt = 0; $attempt < 2; ++$attempt) {
			self::assertSame([], $this->fetch($query));
			self::assertSame([], $this->rows('users'));
			self::assertSame([], $this->rows('posts'));
		}

		$this->pdo->exec('UPDATE users SET id = 1');
		[$user] = $this->fetch($query);
		self::assertSame([['id' => 1]], $this->rows('users'));
		self::assertEqualsCanonicalizing([10, 20], array_column($user->posts, 'id'));
		$this->assertCoverage('posts', 'authorId', RelationCoverage::Full, 1);
	}

	public function testIncompleteSeparateChildLeavesPriorMembershipIntactUntilRetry(): void
	{
		$this->pdo->exec('ALTER TABLE posts RENAME TO original_posts;
			CREATE TABLE posts AS SELECT * FROM original_posts');
		$query = $this->query('users')->select('id');
		$query->posts->select('id', 'authorId')->separate();
		$this->fetch($query, 1);
		$users = $this->rows('users');
		$posts = $this->rows('posts');

		$this->pdo->exec('UPDATE posts SET id = NULL WHERE id = 50');

		try {
			$this->fetch($query, 2);
			self::fail('Expected a separate child with no identity to fail.');
		} catch (RelationLoaderException $error) {
			self::assertStringContainsString('Incomplete identity for posts', $error->getMessage());
		}
		self::assertSame($users, $this->rows('users'));
		self::assertSame($posts, $this->rows('posts'));
		$this->assertCoverage('posts', 'authorId', RelationCoverage::Full, 1);
		$this->assertCoverage('posts', 'authorId', RelationCoverage::Unknown, 2);

		$this->pdo->exec('UPDATE posts SET id = 50 WHERE id IS NULL');
		[$user] = $this->fetch($query, 2);
		self::assertEqualsCanonicalizing([30, 40, 50], array_column($user->posts, 'id'));
		$this->assertCoverage('posts', 'authorId', RelationCoverage::Full, 1, 2);
	}

	public function testFailedChildQueryRollsBackLoadedRecords(): void
	{
		$query = $this->query('users');
		$query->select($query->name);
		$query->posts->select('title');
		$query->posts->tags->select('name');
		$this->pdo->exec('DROP TABLE post_tags');

		try {
			$this->fetch($query);
			self::fail('Expected the child query to fail.');
		} catch (QueryExecutionException) {
			self::assertSame([], $this->rows('users'));
			self::assertSame([], $this->rows('posts'));
		}
	}

	private function query(string $collection, ?ScopeContext $scope = null): SelectQuery
	{
		return new SelectQuery($this->registry->getCollection($collection), $this->executor, scopeContext: $scope);
	}

	/** @return list<stdClass> */
	private function fetch(SelectQuery $query, ?int $id = null): array
	{
		$query->to(stdClass::class)->writable($this->session);

		return $id === null ? $query->fetchAll() : [$query->fetchOne($id)];
	}

	private function rows(string $collection): array
	{
		$records = $this->session->recordStore->query($this->registry->getCollection($collection))->getAll();

		return array_map(static fn (Record $record) => $record->getFields(), $records);
	}

	private function assertCoverage(string $collection, string $field, RelationCoverage $coverage, int ...$ids): void
	{
		foreach ($ids as $id) {
			self::assertSame($coverage, $this->session->recordStore->query(new RecordSlice($this->registry->getCollection($collection), [$field], [$id]))->getCoverage());
		}
	}
}
