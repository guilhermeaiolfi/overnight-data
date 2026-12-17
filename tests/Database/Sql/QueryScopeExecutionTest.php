<?php

declare(strict_types=1);

namespace Tests\ON\Data\Database\Sql;

use ON\Data\Database\ConnectionConfig;
use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Database\Pdo\PdoConnection;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\MutableFirstOfManyRelation;
use ON\Data\Definition\Relation\MutableM2MRelation;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\TransactionalCommandExecutorInterface;
use ON\Data\ORM\Session;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\Exception\RecursiveScopeException;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Expression\SubqueryExpression;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\JoinType;
use function ON\Data\Query\query;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Data\Schema\RelationLoadKnowledge;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;

#[RequiresPhpExtension('pdo_sqlite')]
final class QueryScopeExecutionTest extends TestCase
{
	private CountingPdoConnection $connection;

	private Registry $registry;

	private DataRuntime $unscopedRuntime;

	protected function setUp(): void
	{
		$this->connection = new CountingPdoConnection(PdoConnection::connect(new ConnectionConfig('sqlite::memory:')));
		$this->registry = $this->makeRegistry();
		$this->seedDatabase();
		$this->unscopedRuntime = (new SqlRuntimeFactory())->create($this->connection);
	}

	public function testRootReadsFetchAllFetchOneIterateAndRepeatExecution(): void
	{
		$posts = $this->registry->getCollection('posts');
		$runtime = $this->runtimeWith(ScopeSet::empty()
			->with($posts, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))))
			->with($posts, new Scope('policy.tenant', static fn (FieldSourceInterface $s): ConditionInterface => x()->eq($s->field('tenantId'), 1), required: true)));

		$q = $runtime->query($posts);
		$q->select($q->id, $q->title)->orderBy($q->id->asc());

		self::assertSame([
			['id' => 1, 'title' => 'Active T1'],
			['id' => 2, 'title' => 'No Author Active T1'],
			['id' => 5, 'title' => 'T1 Post With Dormant Company'],
		], $q->fetchAll());

		// Repeat execution and surgical opt-out leave required tenant policy active.
		$q->withoutScope('scope.soft_delete');
		self::assertSame([
			['id' => 1, 'title' => 'Active T1'],
			['id' => 2, 'title' => 'No Author Active T1'],
			['id' => 3, 'title' => 'Deleted T1'],
			['id' => 5, 'title' => 'T1 Post With Dormant Company'],
		], $q->fetchAll());

		// Tenant 2 row cannot be read via identity fetchOne.
		self::assertNull($runtime->query($posts)->fetchOne(4));
		self::assertSame('Deleted T1', $runtime->query($posts)->withoutScope('scope.soft_delete')->fetchOne(3)['title']);

		$iteratedIds = [];
		$qIter = $runtime->query($posts);
		foreach ($qIter->select($qIter->id)->orderBy($qIter->id->asc())->iterate() as $row) {
			$iteratedIds[] = $row['id'];
		}
		self::assertSame([1, 2, 5], $iteratedIds);
	}

	public function testCountRespectsScopesAcrossSingleGroupCompositeAndLazyRelationPredicates(): void
	{
		$posts = $this->registry->getCollection('posts');
		$users = $this->registry->getCollection('users');
		$compositeDocs = $this->registry->getCollection('composite_docs');

		$scopes = ScopeSet::empty()
			->with($posts, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))))
			->with($posts, new Scope('policy.tenant', static fn (FieldSourceInterface $s): ConditionInterface => x()->eq($s->field('tenantId'), 1), required: true))
			->with($users, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))))
			->with($compositeDocs, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))));

		$runtime = $this->runtimeWith($scopes);

		self::assertSame(3, $runtime->query($posts)->count());
		self::assertSame(4, $runtime->query($posts)->withoutScope('scope.soft_delete')->count());

		// Grouped count: only visible tenant-1 posts grouped by userId (users 1, 2, 5).
		$grouped = $runtime->query($posts);
		$grouped->select($grouped->userId)->groupBy($grouped->userId);
		self::assertSame(3, $grouped->count());

		// Composite PK count.
		self::assertSame(2, $runtime->query($compositeDocs)->count());

		// Lazy relation predicate uses scoped LEFT JOIN on users.
		$lazy = $runtime->query($posts);
		self::assertSame(1, $lazy->where($lazy->author->name->eq('Ada'))->count());
		$lazyDeletedAuthor = $runtime->query($posts);
		self::assertSame(0, $lazyDeletedAuthor->where($lazyDeletedAuthor->author->name->eq('Deleted Author'))->count());
	}

	public function testJoinedToOneWidensToLeftPropagatesNestedLeftSupportsAliasesAndRunsInOneQuery(): void
	{
		$posts = $this->registry->getCollection('posts');
		$users = $this->registry->getCollection('users');
		$companies = $this->registry->getCollection('companies');

		$scopes = ScopeSet::empty()
			->with($posts, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))))
			->with($posts, new Scope('policy.tenant', static fn (FieldSourceInterface $s): ConditionInterface => x()->eq($s->field('tenantId'), 1), required: true))
			->with($users, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))))
			->with($companies, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))));

		$runtime = $this->runtimeWith($scopes);

		// Non-nullable BelongsTo preserves post 2 when its author is soft-deleted, and nested company stays null too.
		$query = $runtime->query($posts);
		$primaryAuthor = $query->relation('author', 'primaryAuthor')->select('id', 'name');
		$backupAuthor = $query->relation('nullableAuthor', 'backupAuthor')->select('id', 'name');
		$query->author->company->select('id', 'name');
		$query->select($query->id, $query->title, $primaryAuthor, $backupAuthor, $query->author->select('id', 'name'));
		$query->orderBy($query->id->asc());

		$this->connection->reset();
		$rows = $query->fetchAll();

		self::assertCount(1, $this->connection->sql());
		self::assertSame([
			[
				'id' => 1,
				'title' => 'Active T1',
				'primaryAuthor' => ['id' => 1, 'name' => 'Ada'],
				'backupAuthor' => ['id' => 1, 'name' => 'Ada'],
				'author' => ['id' => 1, 'name' => 'Ada', 'company' => ['id' => 1, 'name' => 'Acme']],
			],
			[
				'id' => 2,
				'title' => 'No Author Active T1',
				'primaryAuthor' => null,
				'backupAuthor' => null,
				'author' => null,
			],
			[
				'id' => 5,
				'title' => 'T1 Post With Dormant Company',
				'primaryAuthor' => ['id' => 5, 'name' => 'Dormant Lead'],
				'backupAuthor' => ['id' => 5, 'name' => 'Dormant Lead'],
				'author' => ['id' => 5, 'name' => 'Dormant Lead', 'company' => null],
			],
		], $rows);

		// Nested LEFT propagation even when child collection itself has NO scopes and nullable=false.
		$noCompanyScope = ScopeSet::empty()->with($users, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))));
		$qNoComp = $this->runtimeWith($noCompanyScope)->query($posts);
		$qNoComp->select($qNoComp->id, $qNoComp->author->company->name);
		$qNoComp->where($qNoComp->id->eq(2));
		self::assertSame([
			['id' => 2, 'author.company.name' => null],
		], $qNoComp->fetchAll());

		$qNoCompStruct = $this->runtimeWith($noCompanyScope)->query($posts);
		$qNoCompStruct->author->company->select('name');
		$qNoCompStruct->select($qNoCompStruct->id)->where($qNoCompStruct->id->eq(2));
		self::assertSame([
			['id' => 2, 'author' => null],
		], $qNoCompStruct->fetchAll());

		// Late opt-out after join materialization switches LEFT JOIN back to INNER JOIN on independent copy.
		$mat = $runtime->query($posts);
		$mat->author->getJoinedSource();
		$mat->select($mat->id, $mat->author->select('id', 'name'))->orderBy($mat->id->asc());
		$scopedCopy = $mat->copy();
		$mat->withoutScope('scope.soft_delete');

		$this->connection->reset();
		$scopedRows = $scopedCopy->fetchAll();
		self::assertStringContainsString('LEFT JOIN', $this->connection->sql()[0]);
		self::assertNull($scopedRows[1]['author']);

		$this->connection->reset();
		$unscopedRows = $mat->fetchAll();
		self::assertStringContainsString('INNER JOIN', $this->connection->sql()[0]);
		self::assertSame('Deleted Author', $unscopedRows[1]['author']['name']);
	}

	public function test120ScopedParentsWithToOneLoadInSingleSqlQuery(): void
	{
		for ($i = 100; $i < 220; ++$i) {
			$this->connection->execute("INSERT INTO posts (id, user_id, title, tenant_id, deleted_at, published) VALUES ($i, 1, 'Bulk $i', 1, NULL, 1)");
		}

		$posts = $this->registry->getCollection('posts');
		$users = $this->registry->getCollection('users');
		$runtime = $this->runtimeWith(ScopeSet::empty()
			->with($posts, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))))
			->with($users, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt')))));

		$q = $runtime->query($posts);
		$q->select($q->id, $q->author->select('id', 'name'));

		$this->connection->reset();
		$rows = $q->fetchAll();

		self::assertCount(124, $rows);
		self::assertCount(1, $this->connection->sql());
	}

	public function testAdHocToOneWhereFallsBackToSeparateQueryWhileForcedJoinRejects(): void
	{
		$posts = $this->registry->getCollection('posts');
		$users = $this->registry->getCollection('users');
		$runtime = $this->runtimeWith(ScopeSet::empty()
			->with($users, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt')))));

		$q = $runtime->query($posts);
		$q->author->select('id', 'name')->where($q->author->name->eq('Ada'));
		$q->select($q->id)->orderBy($q->id->asc());
		$rows = $q->fetchAll();

		self::assertSame(['id' => 1, 'name' => 'Ada'], $rows[0]['author']);
		self::assertNull($rows[1]['author']);

		$forced = $runtime->query($posts);
		$forced->author->join()->where($forced->author->name->eq('Ada'));
		$this->expectException(RelationLoaderException::class);
		$forced->fetchAll();
	}

	public function testSeparateLoadsChunkingAndJoinedChildWithoutDuplicatedScopePredicates(): void
	{
		$users = $this->registry->getCollection('users');
		$posts = $this->registry->getCollection('posts');
		$companies = $this->registry->getCollection('companies');

		for ($i = 100; $i < 225; ++$i) {
			$this->connection->execute("INSERT INTO users (id, company_id, manager_id, name, tenant_id, deleted_at) VALUES ($i, 1, NULL, 'User $i', 1, NULL)");
			$this->connection->execute("INSERT INTO posts (id, user_id, title, tenant_id, deleted_at, published) VALUES (" . ($i + 1000) . ", $i, 'Post $i', 1, NULL, 1)");
		}

		$runtime = $this->runtimeWith(ScopeSet::empty()
			->with($posts, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))))
			->with($companies, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt')))));

		$q = $runtime->query($users);
		$q->posts->select('id', 'title');
		$q->select($q->id, $q->company->select('id', 'name'));
		$q->orderBy($q->id->asc());

		$this->connection->reset();
		$rows = $q->fetchAll();

		self::assertCount(128, $rows);
		// 1 root query + 2 chunked HasMany continuation queries (> 100 users)
		self::assertCount(3, $this->connection->sql());
		foreach ([1, 2] as $chunkIdx) {
			self::assertSame(1, substr_count($this->connection->sql()[$chunkIdx], 'deleted_at'));
		}
	}

	public function testRankingForFirstOfManyHasManyLimitOffsetAndPaginatedM2M(): void
	{
		// Duplicate active pivot link (1, 1) tests paginated M2M membership deduplication.
		$this->connection->execute('INSERT INTO post_tags VALUES (1, 1, NULL)');

		$posts = $this->registry->getCollection('posts');
		$comments = $this->registry->getCollection('comments');
		$tags = $this->registry->getCollection('tags');
		$postTags = $this->registry->getCollection('post_tags');

		$runtime = $this->runtimeWith(ScopeSet::empty()
			->with($comments, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))))
			->with($comments, new Scope('policy.tenant', static fn (FieldSourceInterface $s): ConditionInterface => x()->eq($s->field('tenantId'), 1), required: true))
			->with($tags, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))))
			->with($postTags, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt')))));

		$q = $runtime->query($posts);
		$q->latestComment->select('id', 'body');
		$q->comments->select('id', 'body')->orderBy($q->comments->createdAt->desc())->limit(1)->offset(0);
		$q->tags->select('id', 'name')->orderBy($q->tags->id->asc())->limit(2)->offset(0);
		$q->select($q->id)->where($q->id->eq(1));

		$rows = $q->fetchAll();
		self::assertSame(['id' => 2, 'body' => 'Visible Older'], $rows[0]['latestComment']);
		self::assertSame([['id' => 2, 'body' => 'Visible Older']], $rows[0]['comments']);
		self::assertSame([
			['id' => 1, 'name' => 'php'],
			['id' => 4, 'name' => 'sql'],
		], $rows[0]['tags']);
	}

	public function testM2MTargetPivotBothEmptyAndFlatJoins(): void
	{
		$posts = $this->registry->getCollection('posts');
		$tags = $this->registry->getCollection('tags');
		$postTags = $this->registry->getCollection('post_tags');

		$targetOnly = $this->runtimeWith(ScopeSet::empty()->with($tags, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt')))));
		$q1 = $targetOnly->query($posts);
		$q1->select($q1->id, $q1->tags->select('id', 'name'))->where($q1->id->eq(1));
		self::assertSame([
			['id' => 1, 'name' => 'php'],
			['id' => 3, 'name' => 'orm'],
			['id' => 4, 'name' => 'sql'],
		], $q1->fetchAll()[0]['tags']);

		$pivotOnly = $this->runtimeWith(ScopeSet::empty()->with($postTags, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt')))));
		$q2 = $pivotOnly->query($posts);
		$q2->select($q2->id, $q2->tags->select('id', 'name'))->where($q2->id->eq(1));
		self::assertSame([
			['id' => 1, 'name' => 'php'],
			['id' => 2, 'name' => 'hidden_tag'],
			['id' => 4, 'name' => 'sql'],
		], $q2->fetchAll()[0]['tags']);

		// Post 5 has only a soft-unlinked pivot row -> empty M2M list.
		$both = $this->runtimeWith(ScopeSet::empty()
			->with($tags, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))))
			->with($postTags, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt')))));
		$q3 = $both->query($posts);
		$q3->select($q3->id, $q3->tags->select('id', 'name'))->where($q3->id->eq(5));
		self::assertSame([], $q3->fetchAll()[0]['tags']);

		// Flat M2M join respects both pivot & target scopes and widens both joins to LEFT.
		$qFlat = $both->query($posts);
		$qFlat->select($qFlat->id, $qFlat->tags->name->as('tagName'))->orderBy($qFlat->id->asc(), $qFlat->tags->name->asc());
		$this->connection->reset();
		$flatRows = $qFlat->where($qFlat->id->eq(5))->fetchAll();
		self::assertSame([['id' => 5, 'tagName' => null]], $flatRows);
		self::assertSame(2, substr_count($this->connection->sql()[0], 'LEFT JOIN'));
	}

	public function testFlatRelatedPathsSelectionFilterSortGroupAndAggregate(): void
	{
		$posts = $this->registry->getCollection('posts');
		$users = $this->registry->getCollection('users');
		$runtime = $this->runtimeWith(ScopeSet::empty()
			->with($posts, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))))
			->with($posts, new Scope('policy.tenant', static fn (FieldSourceInterface $s): ConditionInterface => x()->eq($s->field('tenantId'), 1), required: true))
			->with($users, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt')))));

		$q = $runtime->query($posts);
		$q->select(
			$q->author->name->as('authorName'),
			x()->count($q->id)->as('total'),
		)
			->groupBy($q->author->name)
			->orderBy($q->author->name->asc());

		self::assertSame([
			['authorName' => null, 'total' => 1],
			['authorName' => 'Ada', 'total' => 1],
			['authorName' => 'Dormant Lead', 'total' => 1],
		], $q->fetchAll());
	}

	public function testSubqueriesInheritEnclosingScopesLateExclusionsAndRejectConflictingSets(): void
	{
		$posts = $this->registry->getCollection('posts');
		$comments = $this->registry->getCollection('comments');
		$tags = $this->registry->getCollection('tags');
		$postTags = $this->registry->getCollection('post_tags');

		$scopes = ScopeSet::empty()
			->with($posts, new Scope('policy.tenant', static fn (FieldSourceInterface $s): ConditionInterface => x()->eq($s->field('tenantId'), 1), required: true))
			->with($comments, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))))
			->with($tags, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))))
			->with($postTags, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))));

		$runtime = $this->runtimeWith($scopes);

		// Unscoped query($comments) embedded before parent calls withoutScope() still inherits parent scopes + exclusions.
		$subComment = query($comments);
		$subComment->where(x()->eq($subComment->id, 1)); // Comment 1 is soft-deleted!

		$parent = $runtime->query($posts);
		$parent->select($parent->id)->where(
			x()->eq($parent->id, 1),
			x()->exists($subComment),
		);
		self::assertSame([], $parent->fetchAll());

		$parent->withoutScope('scope.soft_delete');
		self::assertSame([['id' => 1]], $parent->fetchAll());

		// relatedQuery(tags) respects pivot & target scopes, plus NOT EXISTS, IN, scalar, nested & derived subqueries.
		$qTags = $runtime->query($posts);
		$qTags->select($qTags->id)->where(
			x()->exists($qTags->relatedQuery($qTags->tags, static fn (SelectQuery $sub) => $sub->where($sub->name->eq('orm')))),
		);
		self::assertSame([], $qTags->fetchAll());

		$qNotExists = $runtime->query($posts);
		$qNotExists->select($qNotExists->id)
			->where(
				x()->eq($qNotExists->id, 1),
				x()->notExists($qNotExists->relatedQuery($qNotExists->tags, static fn (SelectQuery $sub) => $sub->where($sub->name->eq('orm')))),
			);
		self::assertSame([['id' => 1]], $qNotExists->fetchAll());

		$inComments = query($comments);
		$inComments->select($inComments->postId)->where(x()->eq($inComments->id, 1));
		$qIn = $runtime->query($posts);
		$qIn->select($qIn->id)->where(x()->in($qIn->id, $inComments));
		self::assertSame([], $qIn->fetchAll());

		$scalarComments = query($comments);
		$scalarComments->select(x()->count($scalarComments->id)->as('cnt'))
			->where(x()->eq($scalarComments->postId, 1));
		$qScalar = $runtime->query($posts);
		$qScalar->select($qScalar->id, (new SubqueryExpression($scalarComments))->as('visible_comments'))
			->where(x()->eq($qScalar->id, 1));
		// Comment 1 is soft-deleted, comments 2 and 3 remain visible without a tenant scope on comments.
		self::assertSame([['id' => 1, 'visible_comments' => 2]], $qScalar->fetchAll());

		$nestedComments = query($comments);
		$nestedTags = query($tags);
		$nestedTags->where($nestedTags->id->eq(2));
		$nestedComments->where(
			$nestedComments->id->eq(2),
			x()->in($nestedComments->id, $nestedTags->select($nestedTags->id)),
		);
		$qNested = $runtime->query($posts);
		$qNested->select($qNested->id)->where(x()->eq($qNested->id, 1), x()->exists($nestedComments));
		// Comment 2 matches Tag 2 only when tag soft-delete is disabled across all 3 nesting levels.
		self::assertSame([], $qNested->fetchAll());
		self::assertSame([['id' => 1]], $qNested->copy()->withoutScope('scope.soft_delete')->fetchAll());

		$innerDerived = $runtime->query($posts);
		$derived = $innerDerived->select($innerDerived->id, $innerDerived->title)->as('visible_posts');
		$outer = $runtime->query($derived)->select($derived->id)->where($derived->id->eq(4));
		self::assertSame([], $outer->fetchAll());

		// Conflicting non-empty ScopeSet throws UnsupportedQueryException.
		$otherSet = ScopeSet::empty()->with($comments, new Scope('scope.other', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))));
		$otherRuntime = $this->runtimeWith($otherSet);
		$qConflict = $runtime->query($posts)->where(x()->exists($otherRuntime->query($comments)));

		$this->expectException(UnsupportedQueryException::class);
		$qConflict->fetchAll();
	}

	public function testRecursionGuardHandlesDirectIndirectSiblingSelfJoinAndCleanup(): void
	{
		$posts = $this->registry->getCollection('posts');
		$users = $this->registry->getCollection('users');
		$comments = $this->registry->getCollection('comments');

		// 1. Direct cycle A -> A
		$direct = $this->runtimeWith(ScopeSet::empty()->with(
			$posts,
			new Scope('policy.self_ref', static fn (FieldSourceInterface $s): ConditionInterface => x()->exists(query($posts))),
		));

		try {
			$direct->query($posts)->fetchAll();
			self::fail('Expected direct recursive scope exception.');
		} catch (RecursiveScopeException $exception) {
			self::assertStringContainsString('posts:policy.self_ref', $exception->getMessage());
		}

		// 2. Indirect cycle A -> B -> A + verify guard unwinds cleanly for normal queries afterward.
		$indirect = $this->runtimeWith(ScopeSet::empty()
			->with($posts, new Scope('policy.check_user', static fn (FieldSourceInterface $s): ConditionInterface => x()->exists(query($users))))
			->with($users, new Scope('policy.check_post', static fn (FieldSourceInterface $s): ConditionInterface => x()->exists(query($posts)))));

		try {
			$indirect->query($posts)->fetchAll();
			self::fail('Expected indirect recursive scope exception.');
		} catch (RecursiveScopeException $exception) {
			self::assertStringContainsString('users:policy.check_post', $exception->getMessage());
			self::assertStringContainsString('posts:policy.check_user', $exception->getMessage());
		}

		// Independent self-join and sibling subqueries work cleanly.
		$safeRuntime = $this->runtimeWith(ScopeSet::empty()
			->with($users, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))))
			->with($comments, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt')))));

		$selfJoin = $safeRuntime->query($users);
		$selfJoin->select($selfJoin->id, $selfJoin->manager->select('id', 'name'))->where($selfJoin->id->eq(5));
		self::assertSame([
			['id' => 5, 'manager' => ['id' => 1, 'name' => 'Ada']],
		], $selfJoin->fetchAll());

		$c1 = query($comments);
		$c1->where($c1->id->eq(2));
		$c2 = query($comments);
		$c2->where($c2->id->eq(3));

		$sibling = $safeRuntime->query($users);
		$sibling->select($sibling->id)->where(
			$sibling->id->eq(1),
			x()->and(
				x()->exists($c1),
				x()->exists($c2),
			),
		);
		self::assertSame([['id' => 1]], $sibling->fetchAll());
	}

	public function testSqlParameterOrderAliasIsolationManualJoinValidationAndManualInnerJoin(): void
	{
		$posts = $this->registry->getCollection('posts');
		$users = $this->registry->getCollection('users');
		$memberships = $this->registry->getCollection('memberships');
		$accounts = $this->registry->getCollection('accounts');

		// Correlated EXISTS policy on joined source (users) that itself joins accounts -> must not shadow j0!
		$scopes = ScopeSet::empty()
			->with($posts, new Scope('policy.tenant', static fn (FieldSourceInterface $s): ConditionInterface => x()->eq($s->field('tenantId'), 1), required: true))
			->with($users, new Scope('policy.active_account', static function (FieldSourceInterface $s) use ($memberships, $accounts): ConditionInterface {
				$sub = query($memberships);
				$acc = $sub->join($accounts, JoinType::INNER, 'acc');
				$acc->on(x()->eq($sub->field('accountId'), $acc->field('id')));
				$sub->where(
					x()->eq($sub->field('userId'), $s->field('id')),
					x()->eq($acc->field('active'), 1),
				);

				return x()->exists($sub);
			}, required: true));

		$runtime = $this->runtimeWith($scopes);
		$q = $runtime->query($posts);
		$q->select($q->id, $q->author->select('id', 'name'))->where(x()->in($q->id, [1, 5]))->orderBy($q->id->asc());

		$this->connection->reset();
		$rows = $q->fetchAll();

		// User 1 has active account 10; user 5 belongs only to inactive account 20.
		self::assertSame([
			['id' => 1, 'author' => ['id' => 1, 'name' => 'Ada']],
			['id' => 5, 'author' => null],
		], $rows);

		$sql = $this->connection->sql()[0];
		self::assertStringContainsString('AS "j0"', $sql);
		self::assertStringContainsString('AS "j1"', $sql);

		// Parameter binding order: JOIN ON param (1) precedes WHERE param (1), no mixed bindings.
		$joinParamScopes = ScopeSet::empty()
			->with($posts, new Scope('policy.tenant', static fn (FieldSourceInterface $s): ConditionInterface => x()->eq($s->field('tenantId'), 1)))
			->with($users, new Scope('policy.user_tenant', static fn (FieldSourceInterface $s): ConditionInterface => x()->eq($s->field('tenantId'), 1)));
		$paramQuery = $this->runtimeWith($joinParamScopes)->query($posts);
		$paramQuery->select($paramQuery->id, $paramQuery->author->select('id'))->where($paramQuery->id->eq(1));
		self::assertCount(1, $paramQuery->fetchAll());

		// Manual JOIN::INNER stays INNER even when target has active scope.
		$manual = $this->runtimeWith($joinParamScopes)->query($posts);
		$manualAuthor = $manual->join($users, JoinType::INNER, 'u');
		$manualAuthor->on(x()->eq($manual->userId, $manualAuthor->id));
		$manual->select($manual->id);

		$this->connection->reset();
		$manual->fetchAll();
		self::assertStringContainsString('INNER JOIN "users"', $this->connection->sql()[0]);

		// Invalid manual join with empty ON still fails even when target has active scope.
		$invalidManual = $this->runtimeWith($joinParamScopes)->query($posts);
		$invalidManual->join($users, JoinType::LEFT, 'bad_u');
		$this->expectException(UnsupportedQueryException::class);
		$invalidManual->fetchAll();
	}

	public function testWritableSessionHydrationHonorsPartialMembershipAndNonRestrictingOptIn(): void
	{
		$posts = $this->registry->getCollection('posts');
		$users = $this->registry->getCollection('users');
		$comments = $this->registry->getCollection('comments');
		$postTags = $this->registry->getCollection('post_tags');

		$restricted = $this->runtimeWith(ScopeSet::empty()
			->with($users, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))))
			->with($comments, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt'))))
			->with($postTags, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s): ConditionInterface => x()->isNull($s->field('deletedAt')))));

		$session = new Session($this->commandExecutor());
		$query = $restricted->query($posts);
		$query->author->select('id', 'name');
		$query->comments->select('id', 'body');
		$query->tags->select('id', 'name');
		$query->select($query->id, $query->title)->where(x()->in($query->id, [2, 5]))->orderBy($query->id->asc());

		/** @var list<stdClass> $loaded */
		$loaded = $query->to(stdClass::class)->writable($session)->fetchAll();

		// Post 2 has restricted null author -> to-one remains unknown (not known-null).
		$post2Key = $posts->getKey(2);
		$post2Record = $session->getRecords()->getByKey($post2Key);
		self::assertNotNull($post2Record);
		self::assertFalse($session->getRelations()->getOrCreateOne($post2Record, 'author')->isBaselineKnown());

		// Empty partial collection (post 5 tags only has soft-deleted pivot row) stays Partial.
		$post5Key = $posts->getKey(5);
		$post5Record = $session->getRecords()->getByKey($post5Key);
		self::assertNotNull($post5Record);
		self::assertSame(
			RelationLoadKnowledge::Partial,
			$session->getRelations()->getOrCreateMany($post5Record, 'tags')->getLoadKnowledge(),
		);

		// Explicit attach on partial collection works cleanly without triggering replace error.
		$knownTag = $session->identify($this->registry->getCollection('tags'), 1);
		$session->relation($loaded[1], 'tags')->attach($knownTag);
		self::assertCount(1, $session->relation($loaded[1], 'tags')->diff()->getAdded());

		// replace() is rejected on partial collection.
		try {
			$session->relation($loaded[0], 'comments')->replace([]);
			self::fail('Expected partial relation replace rejection.');
		} catch (StateException $exception) {
			self::assertStringContainsString('not fully loaded', strtolower($exception->getMessage()));
		}

		// Non-restricting scope preserves Full knowledge so replace() is permitted.
		$fullRuntime = $this->runtimeWith(ScopeSet::empty()->with(
			$comments,
			new Scope('policy.tenant', static fn (FieldSourceInterface $s): ConditionInterface => x()->eq($s->field('tenantId'), 1), required: true, restrictsMembership: false),
		));
		$fullSession = new Session($this->commandExecutor());
		$qFull = $fullRuntime->query($posts);
		$qFull->comments->select('id', 'body');
		$qFull->select($qFull->id)->where($qFull->id->eq(1));
		$post1 = $qFull->to(stdClass::class)->writable($fullSession)->fetchOne();
		self::assertInstanceOf(stdClass::class, $post1);
		$fullSession->relation($post1, 'comments')->replace([]);
		self::assertNotEmpty($fullSession->relation($post1, 'comments')->diff()->getRemoved());
	}

	private function runtimeWith(ScopeSet $scopes): DataRuntime
	{
		return $this->unscopedRuntime->withScopes($scopes);
	}

	private function commandExecutor(): TransactionalCommandExecutorInterface
	{
		$executor = $this->unscopedRuntime->getCommandExecutor();
		self::assertInstanceOf(TransactionalCommandExecutorInterface::class, $executor);

		return $executor;
	}

	private function makeRegistry(): Registry
	{
		$definitions = new Definitions();

		$companies = $definitions->collection('companies')->primaryKey('id');
		$companies->field('id', 'int')->end();
		$companies->field('name', 'string')->end();
		$companies->field('tenantId', 'int')->column('tenant_id')->end();
		$companies->field('deletedAt', 'string')->column('deleted_at')->nullable(true)->end();

		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int')->end();
		$users->field('companyId', 'int')->column('company_id')->nullable(true)->end();
		$users->field('managerId', 'int')->column('manager_id')->nullable(true)->end();
		$users->field('name', 'string')->end();
		$users->field('tenantId', 'int')->column('tenant_id')->end();
		$users->field('deletedAt', 'string')->column('deleted_at')->nullable(true)->end();
		$users->belongsTo('company', 'companies')->innerKey('companyId')->outerKey('id')->nullable(false)->end();
		$users->belongsTo('manager', 'users')->innerKey('managerId')->outerKey('id')->nullable(true)->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('userId')->end();

		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int')->end();
		$posts->field('userId', 'int')->column('user_id')->end();
		$posts->field('title', 'string')->end();
		$posts->field('tenantId', 'int')->column('tenant_id')->end();
		$posts->field('deletedAt', 'string')->column('deleted_at')->nullable(true)->end();
		$posts->field('published', 'bool')->end();
		$posts->belongsTo('author', 'users')->innerKey('userId')->outerKey('id')->nullable(false)->end();
		$posts->belongsTo('nullableAuthor', 'users')->innerKey('userId')->outerKey('id')->nullable(true)->end();
		$posts->hasMany('comments', 'comments')->innerKey('id')->outerKey('postId')->end();
		$posts->relation('latestComment', MutableFirstOfManyRelation::class)
			->collection('comments')
			->innerKey('id')
			->outerKey('postId')
			->orderBy(['createdAt' => 'desc']);
		$posts->relation('tags', MutableM2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('post_tags')
				->innerKey('postId')
				->outerKey('tagId')
				->end();

		$comments = $definitions->collection('comments')->primaryKey('id');
		$comments->field('id', 'int')->end();
		$comments->field('postId', 'int')->column('post_id')->end();
		$comments->field('body', 'string')->end();
		$comments->field('createdAt', 'string')->column('created_at')->end();
		$comments->field('tenantId', 'int')->column('tenant_id')->end();
		$comments->field('deletedAt', 'string')->column('deleted_at')->nullable(true)->end();

		$tags = $definitions->collection('tags')->primaryKey('id');
		$tags->field('id', 'int')->end();
		$tags->field('name', 'string')->end();
		$tags->field('deletedAt', 'string')->column('deleted_at')->nullable(true)->end();

		$postTags = $definitions->collection('post_tags')->primaryKey('postId', 'tagId');
		$postTags->field('postId', 'int')->column('post_id')->end();
		$postTags->field('tagId', 'int')->column('tag_id')->end();
		$postTags->field('deletedAt', 'string')->column('deleted_at')->nullable(true)->end();

		$compositeDocs = $definitions->collection('composite_docs')->primaryKey('tenantId', 'code');
		$compositeDocs->field('tenantId', 'int')->column('tenant_id')->end();
		$compositeDocs->field('code', 'string')->end();
		$compositeDocs->field('deletedAt', 'string')->column('deleted_at')->nullable(true)->end();

		$accounts = $definitions->collection('accounts')->primaryKey('id');
		$accounts->field('id', 'int')->end();
		$accounts->field('active', 'int')->end();

		$memberships = $definitions->collection('memberships')->primaryKey('id');
		$memberships->field('id', 'int')->end();
		$memberships->field('accountId', 'int')->column('account_id')->end();
		$memberships->field('userId', 'int')->column('user_id')->end();
		$registry = $definitions->build();

		return $registry;
	}

	private function seedDatabase(): void
	{
		$c = $this->connection;
		$c->execute('CREATE TABLE companies (id INTEGER PRIMARY KEY, name TEXT, tenant_id INTEGER, deleted_at TEXT NULL)');
		$c->execute('CREATE TABLE users (id INTEGER PRIMARY KEY, company_id INTEGER NULL, manager_id INTEGER NULL, name TEXT, tenant_id INTEGER, deleted_at TEXT NULL)');
		$c->execute('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT, tenant_id INTEGER, deleted_at TEXT NULL, published INTEGER)');
		$c->execute('CREATE TABLE comments (id INTEGER PRIMARY KEY, post_id INTEGER, body TEXT, created_at TEXT, tenant_id INTEGER, deleted_at TEXT NULL)');
		$c->execute('CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT, deleted_at TEXT NULL)');
		$c->execute('CREATE TABLE post_tags (post_id INTEGER, tag_id INTEGER, deleted_at TEXT NULL)');
		$c->execute('CREATE TABLE composite_docs (tenant_id INTEGER, code TEXT, deleted_at TEXT NULL, PRIMARY KEY (tenant_id, code))');
		$c->execute('CREATE TABLE accounts (id INTEGER PRIMARY KEY, active INTEGER)');
		$c->execute('CREATE TABLE memberships (id INTEGER PRIMARY KEY, account_id INTEGER, user_id INTEGER)');

		$c->execute("INSERT INTO companies VALUES (1, 'Acme', 1, NULL), (2, 'Dormant', 1, '2026-01-01')");
		$c->execute("INSERT INTO users VALUES (1, 1, NULL, 'Ada', 1, NULL), (2, 1, 1, 'Deleted Author', 1, '2026-01-01'), (5, 2, 1, 'Dormant Lead', 1, NULL)");
		$c->execute("INSERT INTO posts VALUES (1, 1, 'Active T1', 1, NULL, 1), (2, 2, 'No Author Active T1', 1, NULL, 1), (3, 1, 'Deleted T1', 1, '2026-01-01', 1), (4, 1, 'Active T2', 2, NULL, 1), (5, 5, 'T1 Post With Dormant Company', 1, NULL, 1)");
		$c->execute("INSERT INTO comments VALUES (1, 1, 'Newest Deleted', '2026-06-02 10:00:00', 1, '2026-06-02'), (2, 1, 'Visible Older', '2026-06-01 10:00:00', 1, NULL), (3, 1, 'Wrong Tenant', '2026-06-03 10:00:00', 2, NULL)");
		$c->execute("INSERT INTO tags VALUES (1, 'php', NULL), (2, 'hidden_tag', '2026-01-01'), (3, 'orm', NULL), (4, 'sql', NULL)");
		$c->execute("INSERT INTO post_tags VALUES (1, 1, NULL), (1, 2, NULL), (1, 3, '2026-01-01'), (1, 4, NULL), (5, 1, '2026-01-01')");
		$c->execute("INSERT INTO composite_docs VALUES (1, 'a', NULL), (1, 'b', NULL), (1, 'c', '2026-01-01')");
		$c->execute('INSERT INTO accounts VALUES (10, 1), (20, 0)');
		$c->execute('INSERT INTO memberships VALUES (1, 10, 1), (2, 20, 5)');
	}
}

final class CountingPdoConnection implements ConnectionInterface
{
	/**
	 * @var list<string>
	 */
	private array $queries = [];

	public function __construct(private readonly PdoConnection $inner)
	{
	}

	public function reset(): void
	{
		$this->queries = [];
	}

	/**
	 * @return list<string>
	 */
	public function sql(): array
	{
		return $this->queries;
	}

	public function family(): DatabaseFamily
	{
		return $this->inner->family();
	}

	public function tablePrefix(): string
	{
		return $this->inner->tablePrefix();
	}

	public function fetchAll(string $sql, array $params = []): array
	{
		$this->queries[] = $sql;

		return $this->inner->fetchAll($sql, $params);
	}

	public function fetchOne(string $sql, array $params = []): ?array
	{
		$this->queries[] = $sql;

		return $this->inner->fetchOne($sql, $params);
	}

	public function iterate(string $sql, array $params = []): iterable
	{
		$this->queries[] = $sql;

		return $this->inner->iterate($sql, $params);
	}

	public function execute(string $sql, array $params = []): int
	{
		return $this->inner->execute($sql, $params);
	}

	public function lastInsertId(?string $sequenceName = null): string|false
	{
		return $this->inner->lastInsertId($sequenceName);
	}

	public function isInTransaction(): ?bool
	{
		return $this->inner->isInTransaction();
	}

	public function transaction(callable $callback): mixed
	{
		return $this->inner->transaction($callback);
	}

	public function nativeDriver(): mixed
	{
		return $this->inner->nativeDriver();
	}
}
