<?php

declare(strict_types=1);

namespace Tests\ON\Data\Database\Sql;

use Closure;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Database\Query\SelectExecutor;
use ON\Data\Database\Query\SelectTranslator;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Query\DerivedSelectQuery;
use ON\Data\Query\Exception\DuplicateDerivedOutputColumnException;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Exception\UnknownQueryRelationException;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\SubqueryExpression;
use ON\Data\Query\Join;
use ON\Data\Query\JoinType;
use ON\Data\Query\Relation\LoadStrategy;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\SourceMap;
use function ON\Data\Query\x;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Database\Database;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Support\StubQueryRowProjector;

#[RequiresPhpExtension('pdo_sqlite')]
final class SqlJoinExecutionTest extends TestCase
{
	private PDO $pdo;

	private ?Registry $registry = null;

	private ?DataRuntime $database = null;

	protected function setUp(): void
	{
		$this->pdo = new PDO('sqlite::memory:');
		$this->registry = $this->makeRegistry();
		$this->seedDatabase();
		$this->database = (new SqlRuntimeFactory())->create($this->pdo);
	}

	public function testExplicitJoinSupportsSelectionsConditionsAndOrdering(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$company = $users->join(
			$this->registry->getCollection('companies'),
			JoinType::LEFT,
			'company',
		);
		$company->on(x()->eq($users->companyId, $company->id));

		$rows = $users
			->select($users->name, $company->name)
			->where(x()->eq($company->active, true))
			->orderBy($company->name->asc(), $users->name->asc())
			->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'company' => ['name' => 'Acme']],
			['name' => 'Grace', 'company' => ['name' => 'Acme']],
		], $rows);
	}

	public function testNullableBelongsToUsesAutomaticLeftJoin(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));

		$rows = $users
			->select($users->id, $users->company->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			['id' => 1, 'company' => ['name' => 'Acme']],
			['id' => 2, 'company' => ['name' => 'Acme']],
			['id' => 3, 'company' => null],
		], $rows);
	}

	public function testQualifiedFieldsDistinguishMissingCompaniesFromNullValues(): void
	{
		$this->pdo->exec('UPDATE companies SET name = NULL WHERE id = 1');
		$this->pdo->exec('UPDATE users SET company_id = 999 WHERE id = 2');
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->select('id', 'company.name')->orderBy($users->id->asc());

		self::assertSame([
			['id' => 1, 'company' => ['name' => null]],
			['id' => 2, 'company' => null],
			['id' => 3, 'company' => null],
		], $users->fetchAll());
		$rows = $users->to(stdClass::class)->fetchAll();
		self::assertEquals((object) ['name' => null], $rows[0]->company);
		self::assertNull($rows[1]->company);
		self::assertNull($rows[2]->company);
	}

	public function testRelationFieldsKeepExplicitAliasesOnTheirRequestedPaths(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->select(
			$users->company->name,
			$users->company->name->as('companyName'),
			$users->company->name->as('details.companyName'),
		);

		$expected = [
			'companyName' => 'Acme',
			'details' => ['companyName' => 'Acme'],
			'company' => ['name' => 'Acme'],
		];
		self::assertSame($expected, $users->fetchOne(1));
		self::assertSame($expected, $this->database->query($users->getRepresentationSchema())->fetchOne(1));
		self::assertSame([
			'companyName' => null,
			'details' => ['companyName' => null],
			'company' => null,
		], $users->fetchOne(3));
	}

	public function testJoinedStarCanBeFetchedWithAndWithoutRowAssembly(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$company = $users->join($this->registry->getCollection('companies'), JoinType::LEFT, 'company');
		$company->on(x()->eq($users->companyId, $company->id));

		$users->select($users->id, $company->star())->where(x()->eq($users->id, 1));

		self::assertSame([
			['id' => 1],
		], $users->fetchAll());

		$users->select($users->name->as('user_name'));

		self::assertSame([
			['id' => 1, 'user_name' => 'Ada'],
		], $users->fetchAll());
	}

	public function testDerivedRejectsCollidingRootAndRelatedFieldNames(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));

		$root = $users
			->select($users->id, $users->company->id)
			->where(x()->eq($users->id, 1));

		self::assertSame([
			['id' => 1, 'company' => ['id' => 1]],
		], $root->fetchAll());

		$this->expectException(DuplicateDerivedOutputColumnException::class);
		$this->expectExceptionMessage("duplicate output column 'id'");

		$root->as('user_company');
	}

	public function testDerivedAcceptsAliasedRootAndRelatedFieldNames(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));

		$derived = $users
			->select($users->id, $users->company->id->as('company_id'))
			->where(x()->eq($users->id, 1))
			->as('user_company');

		$rows = $this->database->query($derived)
			->select($derived->field('id'), $derived->field('company_id'))
			->fetchAll();

		self::assertSame([
			['id' => 1, 'company_id' => 1],
		], $rows);
	}

	public function testHasOneJoinExecutes(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));

		$rows = $users
			->select($users->id, $users->profile->bio)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			['id' => 1, 'profile' => ['bio' => 'Mathematician']],
			['id' => 2, 'profile' => ['bio' => 'Compiler pioneer']],
		], $rows);
	}

	public function testUnaliasedFieldsUseTheRelationCardinalityAndMergeWithSelectedChildren(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->select('id', $users->posts->title);
		$users->posts->select('id')->orderBy($users->posts->id->asc());

		self::assertSame([
			'id' => 1,
			'posts' => [['id' => 1, 'title' => 'Hello'], ['id' => 2, 'title' => 'World']],
		], $users->fetchOne(1));
		self::assertSame(['id' => 3, 'posts' => []], $users->fetchOne(3));
	}

	public function testHasManyJoinMultipliesRowsWithoutDeduplication(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));

		$rows = $users
			->select($users->id, $users->posts->title->as('postTitle'))
			->orderBy($users->id->asc(), $users->posts->title->asc())
			->fetchAll();

		self::assertSame([
			['id' => 1, 'postTitle' => 'Hello'],
			['id' => 1, 'postTitle' => 'World'],
			['id' => 2, 'postTitle' => 'Graph'],
		], $rows);
	}

	public function testHasManyStructuredJoinStrategyIsUnsupported(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts->select('id', 'title')->join();

		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('Joined relation loading is not implemented');

		$users->select($users->name)->fetchAll();
	}

	public function testFetchOneLoadsEveryChildForTheFirstRoot(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts->select('id', 'title')->orderBy($users->posts->id->asc());
		$users->select($users->name)->orderBy($users->id->asc());

		self::assertSame([
			'name' => 'Ada',
			'posts' => [['id' => 1, 'title' => 'Hello'], ['id' => 2, 'title' => 'World']],
		], $users->fetchOne());
		self::assertNull($users->fetchOne(999));
		self::assertSame('Grace', $users->fetchOne(2)['name']);
	}

	public function testFetchOnePreservesAliasesPaginationAndQueryReuse(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts->select('id', 'title')->orderBy($users->posts->id->asc());
		$users->select($users->id->as('userId'), $users->name)
			->orderBy($users->id->asc())->limit(1)->offset(0);

		$first = $users->fetchOne();
		self::assertSame(1, $first['userId']);
		self::assertArrayNotHasKey('id', $first);
		self::assertCount(2, $first['posts']);
		self::assertSame($first, $users->fetchOne());
		self::assertSame(1, $users->getLimit());
		self::assertSame(0, $users->getOffset());
	}

	public function testFetchOneLoadsChildrenUsingTheCompleteCompositeRootKey(): void
	{
		$accounts = $this->database->query($this->registry->getCollection('accounts'));
		$accounts->employees->select('name')->orderBy($accounts->employees->name->asc());
		$accounts->select($accounts->name);

		self::assertSame([
			'name' => 'Platform',
			'employees' => [['name' => 'Ada'], ['name' => 'Grace']],
		], $accounts->fetchOne(['tenantId' => 1, 'id' => 10]));
	}

	public function testJoinedBelongsToCanFlatProjectRelatedFieldOntoAuthorRows(): void
	{
		$posts = $this->database->query($this->registry->getCollection('posts'));
		$posts->author
			->select(
				$posts->author->id,
				$posts->author->name,
				$posts->author->company->name->as('companyName'),
			)
			->join();

		$rows = $posts
			->select($posts->title)
			->orderBy($posts->id->asc())
			->fetchAll();

		self::assertSame([
			['title' => 'Hello', 'author' => ['id' => 1, 'name' => 'Ada', 'companyName' => 'Acme']],
			['title' => 'World', 'author' => ['id' => 1, 'name' => 'Ada', 'companyName' => 'Acme']],
			['title' => 'Graph', 'author' => ['id' => 2, 'name' => 'Grace', 'companyName' => 'Acme']],
		], $rows);
		self::assertArrayNotHasKey('company', $rows[0]['author']);
	}

	public function testJoinedBelongsToCanProjectNestedExpressionOntoAuthorRows(): void
	{
		$posts = $this->database->query($this->registry->getCollection('posts'));
		$posts->author
			->select(
				$posts->author->id,
				x()->concat($posts->author->name, '!')->as('bang'),
			)
			->join();

		$rows = $posts
			->select($posts->title)
			->orderBy($posts->id->asc())
			->fetchAll();

		self::assertSame([
			['title' => 'Hello', 'author' => ['id' => 1, 'bang' => 'Ada!']],
			['title' => 'World', 'author' => ['id' => 1, 'bang' => 'Ada!']],
			['title' => 'Graph', 'author' => ['id' => 2, 'bang' => 'Grace!']],
		], $rows);
	}

	public function testHasManySeparateCanProjectNestedExpressionOntoPostRows(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts
			->select(
				$users->posts->title,
				x()->concat($users->posts->title, '!')->as('bang'),
			)
			->separate();

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			[
				'name' => 'Ada',
				'posts' => [
					['title' => 'Hello', 'bang' => 'Hello!'],
					['title' => 'World', 'bang' => 'World!'],
				],
			],
			[
				'name' => 'Grace',
				'posts' => [
					['title' => 'Graph', 'bang' => 'Graph!'],
				],
			],
			[
				'name' => 'Linus',
				'posts' => [],
			],
		], $rows);
	}

	public function testHasManySeparateLimitCanProjectNestedExpressionOntoPostRows(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts
			->select(
				$users->posts->title,
				x()->concat($users->posts->title, '!')->as('bang'),
			)
			->orderBy($users->posts->title->desc())
			->limit(1)
			->separate();

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'posts' => [['title' => 'World', 'bang' => 'World!']]],
			['name' => 'Grace', 'posts' => [['title' => 'Graph', 'bang' => 'Graph!']]],
			['name' => 'Linus', 'posts' => []],
		], $rows);
	}

	public function testJoinedLoadDoesNotCollideWithPublicAliasesLookingLikeColumnIndexKeys(): void
	{
		$posts = $this->database->query($this->registry->getCollection('posts'));
		$posts->author
			->select($posts->author->id, $posts->author->name)
			->join();

		$rows = $posts
			->select($posts->title->as('c0'))
			->orderBy($posts->id->asc())
			->fetchAll();

		self::assertSame([
			['c0' => 'Hello', 'author' => ['id' => 1, 'name' => 'Ada']],
			['c0' => 'World', 'author' => ['id' => 1, 'name' => 'Ada']],
			['c0' => 'Graph', 'author' => ['id' => 2, 'name' => 'Grace']],
		], $rows);
	}

	public function testManyToManyCreatesFlatMultipliedRows(): void
	{
		$articles = $this->database->query($this->registry->getCollection('articles'));

		$rows = $articles
			->select($articles->id, $articles->tags->name->as('tagName'))
			->orderBy($articles->id->asc(), $articles->tags->name->asc())
			->fetchAll();

		self::assertSame([
			['id' => 1, 'tagName' => 'orm'],
			['id' => 1, 'tagName' => 'php'],
			['id' => 2, 'tagName' => 'sqlite'],
		], $rows);
	}

	public function testCompositeDirectRelationJoinExecutes(): void
	{
		$employees = $this->database->query($this->registry->getCollection('employees'));

		$rows = $employees
			->select($employees->name, $employees->account->name)
			->orderBy($employees->name->asc())
			->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'account' => ['name' => 'Platform']],
			['name' => 'Grace', 'account' => ['name' => 'Platform']],
			['name' => 'Linus', 'account' => ['name' => 'Infra']],
		], $rows);
	}

	public function testCompositeNullableManyToManyUsesLeftJoins(): void
	{
		$articles = $this->database->query($this->registry->getCollection('composite_articles'));

		$rows = $articles
			->select($articles->slug, $articles->tags->name->as('tagName'))
			->orderBy($articles->slug->asc(), $articles->tags->name->asc())
			->fetchAll();

		self::assertSame([
			['slug' => 'joins', 'tagName' => 'orm'],
			['slug' => 'joins', 'tagName' => 'php'],
			['slug' => 'lonely', 'tagName' => null],
		], $rows);
	}

	public function testOneRelationCanBeReusedAcrossSelectionConditionAndSorting(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));

		$rows = $users
			->select($users->posts->title->as('postTitle'))
			->where(x()->eq($users->posts->published, true))
			->orderBy($users->posts->title->asc())
			->fetchAll();

		self::assertSame([], $users->getJoins());
		self::assertSame([
			['postTitle' => 'Graph'],
			['postTitle' => 'Hello'],
		], $rows);
	}

	public function testConditionOnlyRelationJoinExecutes(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));

		$rows = $users
			->select($users->id)
			->where(x()->eq($users->company->active, true))
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			['id' => 1],
			['id' => 2],
		], $rows);
	}

	public function testSameTargetCollectionThroughDifferentRelationsUsesDistinctJoins(): void
	{
		$orders = $this->database->query($this->registry->getCollection('orders'));

		$rows = $orders
			->select($orders->billingAddress->city, $orders->shippingAddress->city)
			->orderBy($orders->id->asc())
			->fetchAll();

		self::assertSame([], $orders->getJoins());
		self::assertSame([
			['billingAddress' => ['city' => 'Sao Paulo'], 'shippingAddress' => ['city' => 'Rio']],
			['billingAddress' => ['city' => 'Rio'], 'shippingAddress' => ['city' => 'Sao Paulo']],
		], $rows);
	}

	public function testRelationFieldsWorkInAggregateValueOperationGroupingAndHaving(): void
	{
		$posts = $this->database->query($this->registry->getCollection('posts'));

		$rows = $posts
			->select(
				$posts->author->name->upper()->as('author_name'),
				$posts->id->count()->as('post_count'),
			)
			->groupBy($posts->author->name->upper())
			->having(x()->gt($posts->id->count(), 0))
			->orderBy($posts->author->name->upper()->asc())
			->fetchAll();

		self::assertSame([
			['author_name' => 'ADA', 'post_count' => 2],
			['author_name' => 'GRACE', 'post_count' => 1],
		], $rows);
	}

	public function testRelationJoinWorksInsideNestedQueries(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$posts = $this->registry->getCollection('posts');

		$rows = $users
			->select(
				$users->name,
				(new SubqueryExpression(\ON\Data\Query\query($posts, function (SelectQuery $query) use ($users): void {
					$query
						->select($query->author->name->upper())
						->where(x()->eq($query->userId, $users->id))
						->orderBy($query->id->asc())
						->limit(1);
				})))->as('first_author'),
			)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'first_author' => 'ADA'],
			['name' => 'Grace', 'first_author' => 'GRACE'],
			['name' => 'Linus', 'first_author' => null],
		], $rows);
	}

	public function testItLoadsStructuredBelongsToRelations(): void
	{
		$posts = $this->database->query($this->registry->getCollection('posts'));
		$posts->author->separate();

		$rows = $posts
			->select($posts->id, $posts->title)
			->orderBy($posts->id->asc())
			->fetchAll();

		self::assertSame([
			['id' => 1, 'title' => 'Hello', 'author' => ['id' => 1, 'name' => 'Ada', 'companyId' => 1]],
			['id' => 2, 'title' => 'World', 'author' => ['id' => 1, 'name' => 'Ada', 'companyId' => 1]],
			['id' => 3, 'title' => 'Graph', 'author' => ['id' => 2, 'name' => 'Grace', 'companyId' => 1]],
		], $rows);
	}

	public function testSelectRestrictBelongsToProjectionWithoutExposingJoinKeys(): void
	{
		$posts = $this->database->query($this->registry->getCollection('posts'));
		$posts->author->select('name');

		$rows = $posts
			->select($posts->id)
			->orderBy($posts->id->asc())
			->fetchAll();

		self::assertSame([
			['id' => 1, 'author' => ['name' => 'Ada']],
			['id' => 2, 'author' => ['name' => 'Ada']],
			['id' => 3, 'author' => ['name' => 'Grace']],
		], $rows);
	}

	public function testItLoadsStructuredHasManyRelations(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts->separate();

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			[
				'name' => 'Ada',
				'posts' => [
					['id' => 1, 'userId' => 1, 'title' => 'Hello', 'published' => true],
					['id' => 2, 'userId' => 1, 'title' => 'World', 'published' => false],
				],
			],
			[
				'name' => 'Grace',
				'posts' => [
					['id' => 3, 'userId' => 2, 'title' => 'Graph', 'published' => true],
				],
			],
			[
				'name' => 'Linus',
				'posts' => [],
			],
		], $rows);
	}

	public function testSelectAcceptsRelationRefAndLoadsAllVisibleFields(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));

		$rows = $users
			->select($users->name, $users->posts)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			[
				'name' => 'Ada',
				'posts' => [
					['id' => 1, 'userId' => 1, 'title' => 'Hello', 'published' => true],
					['id' => 2, 'userId' => 1, 'title' => 'World', 'published' => false],
				],
			],
			[
				'name' => 'Grace',
				'posts' => [
					['id' => 3, 'userId' => 2, 'title' => 'Graph', 'published' => true],
				],
			],
			[
				'name' => 'Linus',
				'posts' => [],
			],
		], $rows);
	}

	public function testSeparateHasManyChunksParentKeysAcrossMultipleQueries(): void
	{
		$pdo = $this->pdo;
		for ($id = 4; $id <= 101; $id++) {
			$pdo->prepare('INSERT INTO users (id, name, company_id) VALUES (?, ?, NULL)')
				->execute([$id, 'User' . $id]);
		}

		$executor = new SelectExecutor(Database::fromPdo($this->pdo));
		$recording = new CountingQueryExecutor($executor);
		$users = new SelectQuery($this->registry->getCollection('users'), $recording);
		$users->posts->select('title');

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertCount(101, $rows);
		self::assertSame(['title' => 'Hello'], $rows[0]['posts'][0]);
		self::assertSame([], $rows[100]['posts']);
		// 1 root + 2 child chunks (default batch 100 over 101 parent keys)
		self::assertSame(3, $recording->fetchAllCount());
	}

	public function testDirectConfigAppliesSeparateRelationWhereAndOrderBy(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts
			->select('title')
			->where(x()->eq($users->posts->published, true))
			->orderBy($users->posts->title->desc());

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'posts' => [['title' => 'Hello']]],
			['name' => 'Grace', 'posts' => [['title' => 'Graph']]],
			['name' => 'Linus', 'posts' => []],
		], $rows);
	}

	public function testHasManySeparateLimitReturnsTopNPerParent(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts
			->select('title', 'published')
			->orderBy($users->posts->title->desc())
			->limit(1);

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'posts' => [['title' => 'World', 'published' => false]]],
			['name' => 'Grace', 'posts' => [['title' => 'Graph', 'published' => true]]],
			['name' => 'Linus', 'posts' => []],
		], $rows);
	}

	public function testHasManySeparateLimitPreservesCollectionOrderWithinEachParent(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts
			->select('title')
			->orderBy($users->posts->title->desc())
			->limit(2);

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame(['World', 'Hello'], array_column($rows[0]['posts'], 'title'));
		self::assertSame(['Graph'], array_column($rows[1]['posts'], 'title'));
		self::assertSame([], $rows[2]['posts']);
	}

	public function testHasManySeparateOffsetAndLimitApplyPerParent(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts
			->select('title')
			->orderBy($users->posts->title->desc())
			->offset(1)
			->limit(1);

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'posts' => [['title' => 'Hello']]],
			['name' => 'Grace', 'posts' => []],
			['name' => 'Linus', 'posts' => []],
		], $rows);
	}

	public function testHasManySeparateOffsetWithoutLimitIsSupportedPerParent(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts
			->select('title')
			->orderBy($users->posts->title->desc())
			->offset(1);

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'posts' => [['title' => 'Hello']]],
			['name' => 'Grace', 'posts' => []],
			['name' => 'Linus', 'posts' => []],
		], $rows);
	}

	public function testHasManySeparateLimitRequiresSelectionOrderBy(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts->select('title')->limit(1);

		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('cannot use limit/offset without deterministic orderBy()');

		$users
			->select($users->name)
			->fetchAll();
	}

	public function testHasManyLimitJoinStrategyIsUnsupported(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts
			->join()
			->orderBy($users->posts->title->asc())
			->limit(1);

		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('per-parent limit/offset requires separate-query loading');

		$users
			->select($users->name)
			->fetchAll();
	}

	public function testHasManySeparateWhereFiltersEligibleChildrenBeforeRanking(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts
			->select('title')
			->where(x()->eq($users->posts->published, true))
			->orderBy($users->posts->id->desc())
			->limit(1);

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'posts' => [['title' => 'Hello']]],
			['name' => 'Grace', 'posts' => [['title' => 'Graph']]],
			['name' => 'Linus', 'posts' => []],
		], $rows);
	}

	public function testHasManyLimitedLoadingKeepsRestrictedFieldsAndNestedJoinedRelations(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts
			->select('title')
			->orderBy($users->posts->id->desc())
			->limit(1)
			->author->select('name');

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'posts' => [['title' => 'World', 'author' => ['name' => 'Ada']]]],
			['name' => 'Grace', 'posts' => [['title' => 'Graph', 'author' => ['name' => 'Grace']]]],
			['name' => 'Linus', 'posts' => []],
		], $rows);
		self::assertSame(['title', 'author'], array_keys($rows[0]['posts'][0]));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testHasManyPaginationCountsPostsOnceWhenCommentsMultiplyRows(bool $sortByComment): void
	{
		$this->pdo->exec("INSERT INTO comments VALUES (4, 1, 1, 'Another')");
		$users = $this->database->query($this->registry->getCollection('users'));
		$posts = $users->posts;
		$posts->select('title')->where($posts->comments->id->gt(0))
			->orderBy($sortByComment ? $posts->comments->body->asc() : $posts->id->asc())
			->offset(1)->limit(1);

		$rows = $users->select('name')->orderBy($users->id->asc())->fetchAll();
		self::assertSame([[['title' => 'World']], [], []], array_column($rows, 'posts'));
	}

	public function testHasManyLimitedLoadingUsesWindowedDerivedQuery(): void
	{
		$executor = new SelectExecutor(Database::fromPdo($this->pdo));
		$recording = new RecordingQueryExecutor(
			$executor,
			$this->compileSql(...),
		);
		$users = new SelectQuery($this->registry->getCollection('users'), $recording);
		$users->posts
			->select('id', 'title')
			->orderBy($users->posts->title->desc())
			->offset(1)
			->limit(1);

		$users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		$sql = $recording->derivedSql()[0] ?? '';

		self::assertStringContainsString('DENSE_RANK() OVER', $sql);
		self::assertStringContainsString('PARTITION BY', $sql);
		self::assertStringContainsString('"q1"."user_id"', $sql);
		self::assertStringContainsString('WHERE "__ondata_limited_has_many"."__ondata_rank" > ?', $sql);
		self::assertStringContainsString('"__ondata_limited_has_many"."__ondata_rank" <= ?', $sql);
		self::assertMatchesRegularExpression('/ORDER BY "__ondata_limited_has_many"\."c\d+" ASC, "__ondata_limited_has_many"\."__ondata_rank" ASC/', $sql);
		self::assertMatchesRegularExpression('/"__ondata_limited_has_many"\."(c\d+)" AS "\1".*"q1"\."title" AS "\1"/s', $sql);
		self::assertStringNotContainsString('"__ondata_limited_has_many"."user_id"', $sql);
	}

	public function testHasManySeparateLimitJoinsNestedAuthorWithSimpleColumnIndexAliases(): void
	{
		$executor = new SelectExecutor(Database::fromPdo($this->pdo));
		$recording = new RecordingQueryExecutor(
			$executor,
			$this->compileSql(...),
		);
		$users = new SelectQuery($this->registry->getCollection('users'), $recording);
		$users->posts
			->select('title')
			->orderBy($users->posts->title->desc())
			->limit(1)
			->separate();
		$users->posts->author->select('name');

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'posts' => [['title' => 'World', 'author' => ['name' => 'Ada']]]],
			['name' => 'Grace', 'posts' => [['title' => 'Graph', 'author' => ['name' => 'Grace']]]],
			['name' => 'Linus', 'posts' => []],
		], $rows);

		$sql = $recording->derivedSql()[0] ?? '';

		self::assertMatchesRegularExpression('/"__ondata_limited_has_many"\."c\d+" AS "c\d+"/', $sql);
		self::assertStringNotContainsString('"__ondata_limited_has_many"."author"."name"', $sql);
	}

	public function testHasManyLimitSupportsCompositeRelationKeysAndCompositeTargetPrimaryKeyTieBreakers(): void
	{
		$employees = $this->database->query($this->registry->getCollection('employees'));
		$employees->badges
			->select('badgeId', 'label')
			->orderBy($employees->badges->label->desc())
			->limit(2);

		$rows = $employees
			->select($employees->name)
			->orderBy($employees->name->asc())
			->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'badges' => [['badgeId' => 1, 'label' => 'Core'], ['badgeId' => 2, 'label' => 'Core']]],
			['name' => 'Grace', 'badges' => [['badgeId' => 1, 'label' => 'Compiler']]],
			['name' => 'Linus', 'badges' => [['badgeId' => 1, 'label' => 'Kernel']]],
		], $rows);
	}

	public function testSeparateBelongsToRelationWhereDoesNotFilterRootRows(): void
	{
		$posts = $this->database->query($this->registry->getCollection('posts'));
		$posts->author
			->separate()
			->select('name')
			->where(x()->eq($posts->author->name, 'Ada'));

		$rows = $posts
			->select($posts->title)
			->orderBy($posts->id->asc())
			->fetchAll();

		self::assertSame([
			['title' => 'Hello', 'author' => ['name' => 'Ada']],
			['title' => 'World', 'author' => ['name' => 'Ada']],
			['title' => 'Graph', 'author' => null],
		], $rows);
	}

	public function testSelectLoadTheRelationAndRestrictPublicFields(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts->select('title');

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			[
				'name' => 'Ada',
				'posts' => [
					['title' => 'Hello'],
					['title' => 'World'],
				],
			],
			[
				'name' => 'Grace',
				'posts' => [
					['title' => 'Graph'],
				],
			],
			[
				'name' => 'Linus',
				'posts' => [],
			],
		], $rows);
	}

	public function testJoinedRelationWhereAndOrderByAreRejectedForStructuredLoading(): void
	{
		$posts = $this->database->query($this->registry->getCollection('posts'));

		try {
			$posts->author->join()->where(x()->eq($posts->author->name, 'Ada'));
			$posts->fetchAll();
			self::fail('Expected joined relation where rejection.');
		} catch (RelationLoaderException $exception) {
			self::assertStringContainsString('conditions that are not supported', $exception->getMessage());
		}

		$posts = $this->database->query($this->registry->getCollection('posts'));

		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('ordering that is not supported');
		$posts->author->join()->orderBy($posts->author->name->asc());
		$posts->fetchAll();
	}

	public function testRepeatedStructuredLoadStrategiesUseLatestCall(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));

		$users->posts->strategy(LoadStrategy::JOIN)->strategy(LoadStrategy::SEPARATE_QUERY);

		self::assertSame(LoadStrategy::SEPARATE_QUERY, $users->getSelectedRelations()[0]->getStrategy());
	}

	public function testM2MJoinPreservesAnExistingThroughAlias(): void
	{
		$roles = $this->registry->getCollection('roles');
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->join($roles, name: 'roles@through');
		$users->roles->getJoinedSource();

		$names = array_map(static fn ($join): string => $join->getName(), $users->getJoins());
		self::assertSame(['roles@through', 'roles@through_2', 'roles'], $names);
	}

	public function testItProjectsM2MTargetsWithoutExposingThroughRows(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->roles->separate();

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			[
				'name' => 'Ada',
				'roles' => [
					['id' => 10, 'name' => 'Admin'],
					['id' => 11, 'name' => 'Editor'],
				],
			],
			[
				'name' => 'Grace',
				'roles' => [
					['id' => 10, 'name' => 'Admin'],
				],
			],
			[
				'name' => 'Linus',
				'roles' => [],
			],
		], $rows);
	}

	public function testM2MStructuredLoadingUsesThroughRowsToAttachSharedTargets(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->roles->select('name');

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'roles' => [['name' => 'Admin'], ['name' => 'Editor']]],
			['name' => 'Grace', 'roles' => [['name' => 'Admin']]],
			['name' => 'Linus', 'roles' => []],
		], $rows);
	}

	public function testRelationAliasesIndependentlyLoadTheSameDefinition(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$published = $users->relation('posts', as: 'publishedPosts');
		$drafts = $users->relation('posts', as: 'draftPosts');
		$published->select('title')->where($published->published->eq(true));
		$drafts->select('title')->where($drafts->published->eq(false));
		$published->relation('comments', as: 'replies')->select('body');
		$drafts->relation('comments', as: 'replies')->select('body');

		$users->select($users->name)->orderBy($users->id->asc());
		self::assertSame([
			[
				'name' => 'Ada',
				'publishedPosts' => [['title' => 'Hello', 'replies' => [['body' => 'First']]]],
				'draftPosts' => [['title' => 'World', 'replies' => [['body' => 'Second']]]],
			],
			[
				'name' => 'Grace',
				'publishedPosts' => [['title' => 'Graph', 'replies' => [['body' => 'Third']]]],
				'draftPosts' => [],
			],
			['name' => 'Linus', 'publishedPosts' => [], 'draftPosts' => []],
		], $users->copy()->fetchAll());
	}

	public function testAliasedRelationsCannotBeUsedAsWritableProjections(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->relation('posts', as: 'recentPosts')->select('title');

		$schema = $users->getRepresentationSchema();
		self::assertTrue($schema->hasRelation('recentPosts'));
		self::assertSame($users->fetchAll(), $this->database->query($schema)->fetchAll());
		$this->expectException(InvalidSchemaException::class);
		$users->to(stdClass::class)->writable($this->database->session())->fetchAll();
	}

	#[TestWith(['update'])]
	#[TestWith(['create'])]
	public function testAliasedFetchSchemasCannotBeUsedBySessions(string $operation): void
	{
		$collection = $this->registry->getCollection('users');
		$users = $this->database->query($collection);
		$users->relation('company', as: 'employer')->select('id', 'name');
		$users->relation('company', as: 'billing')->select('id', 'name');
		$row = $users->select($users->id)->where($users->id->eq(1))->fetchOne();
		$item = (object) [
			'id' => $row['id'],
			'employer' => (object) ['id' => $row['employer']['id'], 'name' => 'First edit'],
			'billing' => (object) ['id' => $row['billing']['id'], 'name' => 'Second edit'],
		];
		$schema = $users->getFetchSchema();
		self::assertNotNull($schema);
		$session = $this->database->session();

		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage('Read-only representation schemas cannot be used for writes.');
		match ($operation) {
			'update' => $session->update($item, $schema),
			'create' => $session->create($item, $schema),



		};
	}

	public function testFlatAliasedFetchSchemaCannotBeUsedBySessions(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$employer = $users->relation('company', as: 'employer');
		$plain = (object) $users->select($users->id, $employer->name->as('employerName'))
			->where($users->id->eq(1))->fetchOne();
		self::assertSame('Acme', $plain->employerName);
		self::assertNull($users->getFetchSchema());

		$users->posts->select('id');
		$item = (object) $users->fetchOne();
		self::assertSame('Acme', $item->employerName);
		$schema = $users->getFetchSchema();
		self::assertNotNull($schema);

		$this->expectException(InvalidSchemaException::class);
		$this->database->session()->update($item, $schema);
	}

	public function testNestedStarDoesNotBypassTheWritableAliasGuard(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$posts = $users->relation('posts');
		$writer = $posts->relation('author', as: 'writer');
		$posts->select($posts->all(), $writer->name->as('writerName'));

		$schema = $users->getRepresentationSchema();
		$this->expectException(InvalidSchemaException::class);
		$schema->assertWritable();
	}

	public function testItProjectsFlatFieldsThroughAliasedRelationsInSeparateQueries(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$company = $users->relation('company', as: 'employer');
		$published = $users->relation('posts', as: 'publishedPosts')->separate();
		$writer = $published->relation('author', as: 'writer');
		$published->select($published->title, $writer->name->as('writerName'))
			->where($published->published->eq(true));

		$rows = $users->select($users->name, $company->name->as('employerName'))
			->where($users->id->eq(1))->fetchAll();

		self::assertSame([[
			'name' => 'Ada',
			'employerName' => 'Acme',
			'publishedPosts' => [['title' => 'Hello', 'writerName' => 'Ada']],
		]], $rows);
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testRelationLookupRequiresTheDefinitionName(bool $nested): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$source = $nested ? $users->relation('posts') : $users;
		$name = $nested ? 'author' : 'posts';
		$aliased = $source->relation($name, as: 'alternate');

		self::assertSame($aliased, $source->relation($name, as: 'alternate'));
		$this->expectException(UnknownQueryRelationException::class);
		$this->expectExceptionMessage("Unknown query relation 'alternate'");
		$source->relation('alternate');
	}

	public function testRelationAliasCannotShadowAField(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));

		$this->expectException(RelationSelectionException::class);
		$users->relation('posts', as: 'name');
	}

	public function testNullableM2MWithAMissingTargetKeepsTheOwnerWithoutCreatingAnItem(): void
	{
		$definitions = $this->makeDefinitions();
		$definitions->getCollection('users')->getRelation('roles')->nullable(true);
		$users = $definitions->build()->getCollection('users');
		$this->pdo->exec('INSERT INTO user_roles (user_id, role_id) VALUES (3, 99)');

		$flat = $this->database->query($users);
		$flat->select('name', $flat->roles->name->as('role'));
		self::assertSame(['name' => 'Linus', 'role' => null], $flat->fetchOne(3));

		$query = $this->database->query($users);
		$query->select('name')->where(x()->notExists($query->relatedQuery($query->roles)));
		$query->roles->select('name')->limit(1);
		self::assertSame([['name' => 'Linus', 'roles' => []]], $query->copy()->fetchAll());
	}

	public function testKeyedMembershipPagesMatchOrdinaryLinksAcrossBatches(): void
	{
		$definitions = $this->makeDefinitions();
		$links = $definitions->getCollection('user_roles');
		$links->field('slot', 'int');
		$links->primaryKey('user_id', 'role_id', 'slot');
		$links->belongsTo('role', 'roles')->innerKey('role_id')->outerKey('id')->nullable(false);
		$definitions->getCollection('users')->hasMany('links', 'user_roles')->innerKey('id')->outerKey('user_id');
		$users = $definitions->build()->getCollection('users');
		$this->pdo->exec('ALTER TABLE user_roles ADD COLUMN slot INTEGER NOT NULL DEFAULT 1');
		$this->pdo->exec("WITH RECURSIVE ids(id) AS (VALUES(4) UNION ALL SELECT id+1 FROM ids WHERE id < 101)
			INSERT INTO users (id, name) SELECT id, 'User' || id FROM ids");
		$this->pdo->exec('INSERT INTO user_roles VALUES (1, 10, 2), (101, 10, 1), (101, 11, 1)');

		$query = $this->database->query($users);
		$query->select('id')->orderBy($query->id->asc());
		$roles = $query->roles;
		$roles->select('name')->where($roles->permissions->id->gt(0))->offset(1)->limit(1);
		$ordinary = $query->links;
		$ordinary->select($ordinary->role->name->as('name'))->where($ordinary->role->permissions->id->gt(0))
			->orderBy($ordinary->role_id->asc())->offset(1)->limit(1);

		$rows = $query->fetchAll();
		self::assertSame(RelationCoverage::Partial, $roles->getCoverage());
		self::assertSame($ordinary->getCoverage(), $roles->getCoverage());
		self::assertSame([['name' => 'Admin']], $rows[0]['roles']);
		self::assertSame([], $rows[1]['roles']);
		self::assertSame([['name' => 'Editor']], $rows[100]['roles']);
		self::assertSame(array_column($rows, 'links'), array_column($rows, 'roles'));
	}

	public function testM2MStructuredPaginationRanksDistinctTargetsPerParent(): void
	{
		$this->pdo->exec('INSERT INTO user_roles (user_id, role_id) VALUES (1, 11), (2, 11)');
		$recording = new RecordingQueryExecutor(new SelectExecutor(Database::fromPdo($this->pdo)), $this->compileSql(...));
		$users = new SelectQuery($this->registry->getCollection('users'), $recording);
		$roles = $users->roles;
		$roles->select('name')->orderBy($roles->name->desc())->offset(1)->limit(1);

		$rows = $users->select($users->name)->orderBy($users->id->asc())->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'roles' => [['name' => 'Admin']]],
			['name' => 'Grace', 'roles' => [['name' => 'Admin']]],
			['name' => 'Linus', 'roles' => []],
		], $rows);
		$sql = $recording->derivedSql()[0];
		self::assertSame(1, substr_count($sql, ' OVER '));
		self::assertStringContainsString('DENSE_RANK()', $sql);
	}

	public function testM2MStructuredPaginationUsesPrimaryKeyOrderByDefault(): void
	{
		$this->pdo->exec('ALTER TABLE roles ADD COLUMN active INTEGER NOT NULL DEFAULT 1');
		$definitions = $this->makeDefinitions();
		$definitions->getCollection('roles')?->field('active', 'bool');
		$registry = $definitions->build();
		$users = $this->database->query($registry->getCollection('users'));
		$users->roles->select('name', 'active')->limit(1);

		$rows = $users->select($users->name)->orderBy($users->id->asc())->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'roles' => [['name' => 'Admin', 'active' => true]]],
			['name' => 'Grace', 'roles' => [['name' => 'Admin', 'active' => true]]],
			['name' => 'Linus', 'roles' => []],
		], $rows);
	}

	public function testM2MStructuredPaginationCountsEachTargetOnceWhenSortingByToManyFields(): void
	{
		foreach ([['Admin'], ['Editor'], []] as $offset => $expected) {
			$users = $this->database->query($this->registry->getCollection('users'));
			$roles = $users->roles;
			$roles->select('name')->orderBy($roles->permissions->id->asc())->offset($offset)->limit(1);
			$row = $users->select($users->id)->where($users->id->eq(1))->fetchOne();

			self::assertSame($expected, array_column($row['roles'], 'name'), "Unexpected page at offset {$offset}.");
		}
	}

	public function testM2MStructuredPaginationPartitionsByEveryParentKeyField(): void
	{
		$this->pdo->exec("INSERT INTO composite_articles VALUES (2, 'joins', 'Other')");
		$this->pdo->exec("INSERT INTO composite_tags VALUES (2, 'sqlite', 'sqlite')");
		$this->pdo->exec("INSERT INTO composite_article_tag VALUES (2, 'joins', 2, 'sqlite')");
		$articles = $this->database->query($this->registry->getCollection('composite_articles'));
		$articles->tags->select('name')->limit(1);

		$rows = $articles
			->select($articles->tenantId, $articles->slug)
			->orderBy($articles->tenantId->asc(), $articles->slug->asc())
			->fetchAll();

		self::assertSame([
			['tenantId' => 1, 'slug' => 'joins', 'tags' => [['name' => 'orm']]],
			['tenantId' => 1, 'slug' => 'lonely', 'tags' => []],
			['tenantId' => 2, 'slug' => 'joins', 'tags' => [['name' => 'sqlite']]],
		], $rows);
	}

	public function testM2MAliasesLoadIndependentPagesWithTypedFields(): void
	{
		$this->pdo->exec('ALTER TABLE roles ADD COLUMN active INTEGER NOT NULL DEFAULT 1');
		$this->pdo->exec('UPDATE roles SET active = 0 WHERE id = 11');
		$definitions = $this->makeDefinitions();
		$definitions->getCollection('roles')?->field('active', 'bool');
		$registry = $definitions->build();
		$users = $this->database->query($registry->getCollection('users'));
		$first = $users->relation('roles', as: 'firstRole');
		$next = $users->relation('roles', as: 'nextRole');
		$first->select('name', 'active')->orderBy($first->relation('permissions', as: 'permissionSort')->id->asc())->limit(1);
		$next->select('name', 'active')->orderBy($next->permissions->id->asc())->offset(1)->limit(1);

		$rows = $users->select($users->name)->orderBy($users->id->asc())->copy()->fetchAll();
		self::assertSame([
			['name' => 'Ada', 'firstRole' => [['name' => 'Admin', 'active' => true]], 'nextRole' => [['name' => 'Editor', 'active' => false]]],
			['name' => 'Grace', 'firstRole' => [['name' => 'Admin', 'active' => true]], 'nextRole' => []],
			['name' => 'Linus', 'firstRole' => [], 'nextRole' => []],
		], $rows);
	}

	public function testItLoadsNestedRelationsBelowM2MTargetBranches(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->roles->permissions->separate();

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			[
				'name' => 'Ada',
				'roles' => [
					[
						'permissions' => [
							['id' => 100, 'roleId' => 10, 'name' => 'manage_users'],
							['id' => 101, 'roleId' => 10, 'name' => 'deploy'],
						],
					],
					[
						'permissions' => [
							['id' => 102, 'roleId' => 11, 'name' => 'edit_content'],
						],
					],
				],
			],
			[
				'name' => 'Grace',
				'roles' => [
					[
						'permissions' => [
							['id' => 100, 'roleId' => 10, 'name' => 'manage_users'],
							['id' => 101, 'roleId' => 10, 'name' => 'deploy'],
						],
					],
				],
			],
			[
				'name' => 'Linus',
				'roles' => [],
			],
		], $rows);
	}

	public function testM2MStructuredLoadingSupportsCompositeParentAndThroughKeys(): void
	{
		$articles = $this->database->query($this->registry->getCollection('composite_articles'));
		$articles->tags->separate();

		$rows = $articles
			->select($articles->slug)
			->orderBy($articles->slug->asc())
			->fetchAll();

		self::assertSame([
			[
				'slug' => 'joins',
				'tags' => [
					['tenantId' => 1, 'slug' => 'php', 'name' => 'php'],
					['tenantId' => 1, 'slug' => 'orm', 'name' => 'orm'],
				],
			],
			[
				'slug' => 'lonely',
				'tags' => [],
			],
		], $rows);
	}

	public function testSelectRejectEmptySelections(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));

		$this->expectException(RelationSelectionException::class);
		$users->posts->select();
	}

	public function testItKeepsIntermediateRelationsVisibleButStructuralByDefault(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts->author->separate();

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			[
				'name' => 'Ada',
				'posts' => [
					['author' => ['id' => 1, 'name' => 'Ada', 'companyId' => 1]],
					['author' => ['id' => 1, 'name' => 'Ada', 'companyId' => 1]],
				],
			],
			[
				'name' => 'Grace',
				'posts' => [
					['author' => ['id' => 2, 'name' => 'Grace', 'companyId' => 1]],
				],
			],
			[
				'name' => 'Linus',
				'posts' => [],
			],
		], $rows);
	}

	public function testNestedRelationBranchesCanUseIndependentFieldLists(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts->select('title')->author->select('name');

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			[
				'name' => 'Ada',
				'posts' => [
					['title' => 'Hello', 'author' => ['name' => 'Ada']],
					['title' => 'World', 'author' => ['name' => 'Ada']],
				],
			],
			[
				'name' => 'Grace',
				'posts' => [
					['title' => 'Graph', 'author' => ['name' => 'Grace']],
				],
			],
			[
				'name' => 'Linus',
				'posts' => [],
			],
		], $rows);
	}

	public function testItMergesRepeatedRelationSelections(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts->select('id');
		$users->posts->select('title');

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			[
				'name' => 'Ada',
				'posts' => [
					['id' => 1, 'title' => 'Hello'],
					['id' => 2, 'title' => 'World'],
				],
			],
			[
				'name' => 'Grace',
				'posts' => [
					['id' => 3, 'title' => 'Graph'],
				],
			],
			[
				'name' => 'Linus',
				'posts' => [],
			],
		], $rows);
	}

	public function testStrategyConfigurationKeepsStructuredFieldSelection(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts->select('title')->separate();

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			[
				'name' => 'Ada',
				'posts' => [
					['title' => 'Hello'],
					['title' => 'World'],
				],
			],
			[
				'name' => 'Grace',
				'posts' => [
					['title' => 'Graph'],
				],
			],
			[
				'name' => 'Linus',
				'posts' => [],
			],
		], $rows);
	}

	public function testExplicitIntermediateLoadKeepsParentBranchVisible(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts->separate()->author->separate();

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			[
				'name' => 'Ada',
				'posts' => [
					['id' => 1, 'userId' => 1, 'title' => 'Hello', 'published' => true, 'author' => ['id' => 1, 'name' => 'Ada', 'companyId' => 1]],
					['id' => 2, 'userId' => 1, 'title' => 'World', 'published' => false, 'author' => ['id' => 1, 'name' => 'Ada', 'companyId' => 1]],
				],
			],
			[
				'name' => 'Grace',
				'posts' => [
					['id' => 3, 'userId' => 2, 'title' => 'Graph', 'published' => true, 'author' => ['id' => 2, 'name' => 'Grace', 'companyId' => 1]],
				],
			],
			[
				'name' => 'Linus',
				'posts' => [],
			],
		], $rows);
	}

	public function testHiddenIntermediateBranchesPromoteVisibleDescendants(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts->hidden()->author->separate();

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			[
				'name' => 'Ada',
				'author' => [
					['id' => 1, 'name' => 'Ada', 'companyId' => 1],
				],
			],
			[
				'name' => 'Grace',
				'author' => [
					['id' => 2, 'name' => 'Grace', 'companyId' => 1],
				],
			],
			[
				'name' => 'Linus',
				'author' => [],
			],
		], $rows);
	}

	public function testMergedSelectionsPromoteHiddenBranchesWithoutDuplicatingOutput(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts->hidden()->author->separate();
		$users->posts->visible()->separate();

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			[
				'name' => 'Ada',
				'posts' => [
					['id' => 1, 'userId' => 1, 'title' => 'Hello', 'published' => true, 'author' => ['id' => 1, 'name' => 'Ada', 'companyId' => 1]],
					['id' => 2, 'userId' => 1, 'title' => 'World', 'published' => false, 'author' => ['id' => 1, 'name' => 'Ada', 'companyId' => 1]],
				],
			],
			[
				'name' => 'Grace',
				'posts' => [
					['id' => 3, 'userId' => 2, 'title' => 'Graph', 'published' => true, 'author' => ['id' => 2, 'name' => 'Grace', 'companyId' => 1]],
				],
			],
			[
				'name' => 'Linus',
				'posts' => [],
			],
		], $rows);
	}

	public function testHiddenIntermediatePluralBranchesPreserveDistinctPromotedRecords(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->posts->hidden()->comments->author->separate();

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			[
				'name' => 'Ada',
				'comments' => [
					['author' => ['id' => 1, 'name' => 'Ada', 'companyId' => 1]],
					['author' => ['id' => 2, 'name' => 'Grace', 'companyId' => 1]],
				],
			],
			[
				'name' => 'Grace',
				'comments' => [
					['author' => ['id' => 1, 'name' => 'Ada', 'companyId' => 1]],
				],
			],
			[
				'name' => 'Linus',
				'comments' => [],
			],
		], $rows);
	}

	public function testFirstOfManySeparateLoadingReturnsSingleOrderedChildPerParent(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->latestPost->select('id', 'title');

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'latestPost' => ['id' => 11, 'title' => 'Alpha']],
			['name' => 'Grace', 'latestPost' => ['id' => 20, 'title' => 'Beta']],
			['name' => 'Linus', 'latestPost' => null],
		], $rows);
	}

	public function testFirstOfManySeparateLoadingUsesWindowedDerivedQuery(): void
	{
		$executor = new SelectExecutor(Database::fromPdo($this->pdo));
		$recording = new RecordingQueryExecutor(
			$executor,
			$this->compileSql(...),
		);
		$users = new SelectQuery($this->registry->getCollection('users'), $recording);
		$users->latestPost->select('id', 'title', 'createdAt');

		$users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		$sql = $recording->derivedSql()[0] ?? '';

		self::assertStringContainsString('ROW_NUMBER() OVER', $sql);
		self::assertStringContainsString('PARTITION BY', $sql);
		self::assertStringContainsString('ORDER BY', $sql);
		self::assertMatchesRegularExpression('/"q1"\."created_at" AS "(c\d+)"/', $sql);
		self::assertMatchesRegularExpression('/"__ondata_first_of_many"\."c\d+" AS "c\d+"/', $sql);
		self::assertStringNotContainsString('"__ondata_first_of_many"."created_at"', $sql);
		self::assertStringContainsString('__ondata_rank', $sql);
		self::assertStringContainsString('WHERE "__ondata_first_of_many"."__ondata_rank" = ?', $sql);
		// MySQL rejects derived tables with duplicate output names; DEFAULT * must not
		// remain beside projected columns in the windowed subquery.
		self::assertSame(1, preg_match_all('/"q1"\."id" AS "c\d+"/', $sql));
	}

	public function testFirstOfManyRequiresExecutorSupportForDerivedWindowedQuery(): void
	{
		$users = new SelectQuery($this->registry->getCollection('users'), new FirstOfManyFallbackExecutor());
		$users->latestPost->select('id', 'title');

		$this->expectException(UnsupportedQueryException::class);
		$this->expectExceptionMessage('subquery-source and window-expression support');

		$users
			->select($users->name)
			->fetchAll();
	}

	public function testFirstOfManyWindowedLoadingKeepsInternalFieldsOutOfPublicOutput(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->latestPost->select('title');

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame(['title'], array_keys($rows[0]['latestPost']));
		self::assertSame(['title'], array_keys($rows[1]['latestPost']));
	}

	public function testFirstOfManyNestedLoadingAttachesBelowSingleChild(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->latestPost->select('title')->author->select('name');

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'latestPost' => ['title' => 'Alpha', 'author' => ['name' => 'Grace']]],
			['name' => 'Grace', 'latestPost' => ['title' => 'Beta', 'author' => ['name' => 'Grace']]],
			['name' => 'Linus', 'latestPost' => null],
		], $rows);
	}

	public function testFirstOfManyNestedDefaultJoinLoadingAttachesAuthor(): void
	{
		$executor = new SelectExecutor(Database::fromPdo($this->pdo));
		$recording = new RecordingQueryExecutor(
			$executor,
			$this->compileSql(...),
		);
		$users = new SelectQuery($this->registry->getCollection('users'), $recording);
		$users->latestPost->author->select('id', 'name');

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'latestPost' => ['author' => ['id' => 2, 'name' => 'Grace']]],
			['name' => 'Grace', 'latestPost' => ['author' => ['id' => 2, 'name' => 'Grace']]],
			['name' => 'Linus', 'latestPost' => null],
		], $rows);

		$sql = $recording->derivedSql()[0] ?? '';

		self::assertStringContainsString('JOIN "users" AS', $sql);
		self::assertStringContainsString('ROW_NUMBER() OVER', $sql);
	}

	public function testFirstOfManyNestedJoinLoadingPreservesChosenChildAuthorState(): void
	{
		$executor = new SelectExecutor(Database::fromPdo($this->pdo));
		$recording = new RecordingQueryExecutor(
			$executor,
			$this->compileSql(...),
		);
		$users = new SelectQuery($this->registry->getCollection('users'), $recording);
		$users->latestPost->select('id', 'title', 'authorId')->author->select('id', 'name');

		$rows = $users
			->select($users->id, $users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			[
				'id' => 1,
				'name' => 'Ada',
				'latestPost' => [
					'id' => 11,
					'title' => 'Alpha',
					'authorId' => 2,
					'author' => ['id' => 2, 'name' => 'Grace'],
				],
			],
			[
				'id' => 2,
				'name' => 'Grace',
				'latestPost' => [
					'id' => 20,
					'title' => 'Beta',
					'authorId' => 2,
					'author' => ['id' => 2, 'name' => 'Grace'],
				],
			],
			[
				'id' => 3,
				'name' => 'Linus',
				'latestPost' => null,
			],
		], $rows);

		self::assertSame($rows[0]['latestPost']['authorId'], $rows[0]['latestPost']['author']['id']);
		self::assertSame(2, $rows[0]['latestPost']['author']['id']);

		$sql = $recording->derivedSql()[0] ?? '';

		self::assertStringContainsString('JOIN "users" AS', $sql);
		self::assertStringContainsString('ROW_NUMBER() OVER', $sql);
		self::assertStringContainsString('WHERE "__ondata_first_of_many"."__ondata_rank" = ?', $sql);
		self::assertMatchesRegularExpression('/"j0"\."id" AS "(c\d+)"/', $sql);
		self::assertMatchesRegularExpression('/"__ondata_first_of_many"\."c\d+" AS "c\d+"/', $sql);
		self::assertStringNotContainsString('"__ondata_first_of_many"."author_id"', $sql);
	}

	public function testFirstOfManyRequiresDefinitionOrderMetadata(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->latestPostMissingOrder->select('title');

		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('requires deterministic orderBy metadata');

		$users
			->select($users->name)
			->fetchAll();
	}

	public function testFirstOfManySupportsSelectionConditionsButRejectsSelectionOrderBy(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->latestPost
			->select('title')
			->where(x()->eq($users->latestPost->title, 'Zulu'));

		$rows = $users
			->select($users->name)
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'latestPost' => ['title' => 'Zulu']],
			['name' => 'Grace', 'latestPost' => null],
			['name' => 'Linus', 'latestPost' => null],
		], $rows);

		$users = $this->database->query($this->registry->getCollection('users'));
		$users->latestPost
			->select('title')
			->orderBy($users->latestPost->title->desc());

		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('FirstOfMany ordering comes from deterministic definition-level orderBy metadata and selection-level orderBy is unsupported');

		$users
			->select($users->name)
			->fetchAll();
	}

	public function testFirstOfManySupportsCompositeRelationKeysAndCompositePrimaryKeys(): void
	{
		$employees = $this->database->query($this->registry->getCollection('employees'));
		$employees->latestBadge->select('badgeId', 'label');

		$rows = $employees
			->select($employees->name)
			->orderBy($employees->name->asc())
			->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'latestBadge' => ['badgeId' => 1, 'label' => 'Core']],
			['name' => 'Grace', 'latestBadge' => ['badgeId' => 1, 'label' => 'Compiler']],
			['name' => 'Linus', 'latestBadge' => ['badgeId' => 1, 'label' => 'Kernel']],
		], $rows);
	}

	public function testFirstOfManyJoinLoadingIsUnsupported(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));

		$this->expectException(UnsupportedQueryException::class);
		$this->expectExceptionMessage('cannot use JOIN loading');

		$users
			->select($users->latestPost->title->as('latestTitle'))
			->fetchAll();
	}

	public function testFirstOfManyLoaderJoinIsUnsupported(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));

		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('cannot use JOIN loading');

		$users->latestPost->getLoader()->join($users->latestPost);
	}

	public function testFirstOfManyStructuredJoinStrategyIsUnsupported(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->latestPost->join();

		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('cannot use JOIN loading');

		$users
			->select($users->name)
			->fetchAll();
	}

	public function testRelationWhereAndOrderByAreRejected(): void
	{
		$users = $this->database->query($this->registry->getCollection('users_with_scoped_posts'));

		try {
			$users->select($users->posts->title->as('postTitle'))->fetchAll();
			self::fail('Expected relation where rejection.');
		} catch (UnsupportedQueryException $exception) {
			self::assertStringContainsString('conditions that are not supported', $exception->getMessage());
		}

		$users = $this->database->query($this->registry->getCollection('users_with_ordered_posts'));

		$this->expectException(UnsupportedQueryException::class);
		$this->expectExceptionMessage('ordering that is not supported');
		$users->select($users->posts->title->as('postTitle'))->fetchAll();
	}

	public function testThroughWhereIsRejected(): void
	{
		$articles = $this->database->query($this->registry->getCollection('articles_with_scoped_tags'));

		$this->expectException(UnsupportedQueryException::class);
		$this->expectExceptionMessage('through conditions that are not supported');
		$articles->select($articles->tags->name->as('tagName'))->fetchAll();
	}

	public function testStructuredManyToManyStillRejectsUnsupportedThroughConstraints(): void
	{
		$articles = $this->database->query($this->registry->getCollection('articles_with_scoped_tags'));
		$articles->tags->separate();

		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('through conditions that are not supported');
		$articles->select($articles->id)->fetchAll();
	}

	public function testMissingKeysAndMissingThroughMetadataBecomeUnsupportedQueryExceptions(): void
	{
		$corrupted = $this->corruptedIncompleteRelationsRegistry();
		$users = $this->database->query($corrupted->getCollection('users_missing_keys'));

		try {
			$users->select($users->posts->title->as('postTitle'))->fetchAll();
			self::fail('Expected missing-key rejection.');
		} catch (UnsupportedQueryException $exception) {
			self::assertStringContainsString('cannot be joined because its key lists are incomplete', $exception->getMessage());
		}

		$articles = $this->database->query($corrupted->getCollection('articles_missing_through'));

		$this->expectException(UnsupportedQueryException::class);
		$this->expectExceptionMessage('is missing through metadata');
		$articles->select($articles->tags->name->as('tagName'))->fetchAll();
	}

	public function testFailedDirectRelationResolutionLeavesNoStoredJoinsAndRetryPreservesOriginalError(): void
	{
		$corrupted = $this->corruptedIncompleteRelationsRegistry();
		$users = $this->database->query($corrupted->getCollection('users_missing_keys'));
		$users->select($users->posts->title->as('postTitle'));

		for ($attempt = 0; $attempt < 2; $attempt++) {
			try {
				$users->fetchAll();
				self::fail('Expected missing-key rejection.');
			} catch (UnsupportedQueryException $exception) {
				self::assertStringContainsString('cannot be joined because its key lists are incomplete', $exception->getMessage());
			}

			self::assertSame([], $users->getJoins());
		}
	}

	public function testFailedManyToManyResolutionLeavesNoStoredJoinsAndRetryPreservesOriginalError(): void
	{
		$corrupted = $this->corruptedIncompleteRelationsRegistry();
		$articles = $this->database->query($corrupted->getCollection('articles_missing_through'));
		$articles->select($articles->tags->name->as('tagName'));

		for ($attempt = 0; $attempt < 2; $attempt++) {
			try {
				$articles->fetchAll();
				self::fail('Expected missing-through rejection.');
			} catch (UnsupportedQueryException $exception) {
				self::assertStringContainsString('is missing through metadata', $exception->getMessage());
			}

			self::assertSame([], $articles->getJoins());
		}
	}

	public function testExplicitJoinWithRelationSourceIsCanonicalizedBeforeStorage(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));

		$users->join(
			$this->registry->getCollection('departments'),
			JoinType::LEFT,
			'department',
			$users->company,
		);

		self::assertSame(['company', 'department'], array_map(
			static fn (Join $join): string => $join->getName(),
			$users->getJoins(),
		));
	}

	public function testExplicitJoinRejectsUnresolvedRelationFieldsInsideOnCondition(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$department = $users->join($this->registry->getCollection('departments'), JoinType::LEFT, 'department');
		$department->on(x()->eq($users->company->id, $department->companyId));

		$this->expectException(UnsupportedQueryException::class);
		$this->expectExceptionMessage('cannot use unresolved relation path "company" inside ON conditions');
		$users->select($users->name)->fetchAll();
	}

	public function testRelatedQueryExistsForHasManyBelongsToAndHasOne(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$rows = $users
			->select($users->name)
			->where(x()->exists(
				$users->relatedQuery(
					$users->posts,
					fn (SelectQuery $posts) => $posts->where(x()->eq($posts->published, true)),
				),
			))
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame([['name' => 'Ada'], ['name' => 'Grace']], $rows);

		$withCompany = $this->database->query($this->registry->getCollection('users'));
		$companyRows = $withCompany
			->select($withCompany->name)
			->where(x()->exists(
				$withCompany->relatedQuery(
					$withCompany->company,
					fn (SelectQuery $company) => $company->where(x()->eq($company->active, true)),
				),
			))
			->orderBy($withCompany->id->asc())
			->fetchAll();

		self::assertSame([['name' => 'Ada'], ['name' => 'Grace']], $companyRows);

		$withProfile = $this->database->query($this->registry->getCollection('users'));
		$profileRows = $withProfile
			->select($withProfile->name)
			->where(x()->exists($withProfile->relatedQuery($withProfile->profile)))
			->orderBy($withProfile->id->asc())
			->fetchAll();

		self::assertSame([['name' => 'Ada'], ['name' => 'Grace']], $profileRows);
	}

	public function testCountReturnsMatchingRootsWithoutMutatingTheQuery(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users
			->where(x()->exists(
				$users->relatedQuery(
					$users->posts,
					fn (SelectQuery $posts) => $posts->where(x()->eq($posts->published, true)),
				),
			))
			->orderBy($users->name->desc())
			->limit(1);

		self::assertSame(2, $users->count());
		self::assertSame(
			[['name' => 'Grace']],
			$users->select($users->name)->fetchAll(),
		);
	}

	public function testCountRemainsStableAcrossFetchesThatGenerateLoaderJoins(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->profile->load();
		self::assertSame(3, $users->count());
		$loaded = $users->select($users->name)->fetchAll();

		self::assertSame([], $users->getJoins());
		self::assertCount(2, $loaded);
		self::assertSame(3, $users->count());
	}

	public function testCountUsesDistinctPrimaryKeyWhenJoinsMultiplyRows(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users
			->where(x()->isNotNull($users->posts->id))
			->orderBy($users->id->asc());

		self::assertSame(2, $users->count());
		self::assertSame(3, count($users->select($users->id, $users->posts->title->as('postTitle'))->fetchAll()));
	}

	public function testCountDeduplicatesCompositePrimaryKeysWhenJoinsMultiplyRows(): void
	{
		$employees = $this->database->query($this->registry->getCollection('employees'));
		$employees
			->where(x()->isNotNull($employees->badges->badgeId))
			->orderBy($employees->name->asc());

		self::assertSame(3, $employees->count());
		self::assertSame(
			5,
			count($employees->select($employees->name, $employees->badges->badgeId->as('badgeId'))->fetchAll()),
		);
	}

	public function testCountPreservesGroupByAndHavingViaDerivedTable(): void
	{
		$posts = $this->database->query($this->registry->getCollection('posts'));
		$posts
			->select(
				$posts->author->name->upper()->as('author_name'),
				$posts->id->count()->as('post_count'),
			)
			->groupBy($posts->author->name->upper())
			->having(x()->gt($posts->id->count(), 1))
			->orderBy($posts->author->name->upper()->asc())
			->limit(10);

		self::assertSame(1, $posts->count());
		self::assertSame([
			['author_name' => 'ADA', 'post_count' => 2],
		], $posts->fetchAll());
	}

	public function testExistsRebindKeepsCorrelatedCountExecutable(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->where(x()->exists(
			$users->relatedQuery(
				$users->posts,
				fn (SelectQuery $posts) => $posts->where(x()->eq($posts->published, true)),
			),
		));

		$filtered = $this->database->query($this->registry->getCollection('users'));
		foreach ($users->getConditions() as $condition) {
			$filtered->where($condition->rebind(SourceMap::of($users, $filtered)));
		}

		$row = $filtered
			->select(x()->count($filtered->all())->as('aggregate_count'))
			->fetchOne();

		self::assertSame(2, (int) ($row['aggregate_count'] ?? 0));
	}

	public function testRebindRemountsCorrelatedSelectAndExecutes(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$scalar = $users->related($this->registry->getCollection('posts'));
		$scalar
			->select($users->id->as('owner_id'))
			->where(x()->eq($scalar->userId, $users->id))
			->limit(1);

		$filtered = $this->database->query($this->registry->getCollection('users'));
		$bound = $scalar->rebind(SourceMap::of($users, $filtered));
		$ownerSelection = $bound->getSelections()->getAll()[0]->getExpression();
		self::assertInstanceOf(AliasedExpression::class, $ownerSelection);
		self::assertSame($filtered, $ownerSelection->getExpression()->getSource());

		$filtered
			->select(
				$filtered->name,
				(new SubqueryExpression($bound))->as('owner_id'),
			)
			->orderBy($filtered->id->asc());

		$rows = $filtered->fetchAll();

		self::assertSame([
			['name' => 'Ada', 'owner_id' => 1],
			['name' => 'Grace', 'owner_id' => 2],
			['name' => 'Linus', 'owner_id' => null],
		], $rows);
	}

	public function testRebindRemountsCorrelatedJoinOnAndExecutes(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$related = $users->related($this->registry->getCollection('posts'));
		$companies = $related->join(
			$this->registry->getCollection('companies'),
			JoinType::INNER,
			'owner_company',
		);
		$companies->on(x()->eq($companies->id, $users->companyId));
		$related->where(x()->eq($related->userId, $users->id));

		$filtered = $this->database->query($this->registry->getCollection('users'));
		$bound = $related->rebind(SourceMap::of($users, $filtered));
		$filtered
			->select($filtered->name)
			->where(x()->exists($bound))
			->orderBy($filtered->id->asc());

		$rows = $filtered->fetchAll();

		$joinOn = $bound->getJoins()[0]->getConditions()[0];
		self::assertSame($filtered, $joinOn->getRight()->getSource());
		self::assertSame([['name' => 'Ada'], ['name' => 'Grace']], $rows);
	}

	public function testRebindRemountsInSubqueryAndExecutesCount(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$related = $users->relatedQuery(
			$users->posts,
			fn (SelectQuery $posts) => $posts->select($posts->userId)->where(x()->eq($posts->published, true)),
		);
		$users->where(x()->in($users->id, $related));

		$filtered = $this->database->query($this->registry->getCollection('users'));
		foreach ($users->getConditions() as $condition) {
			$filtered->where($condition->rebind(SourceMap::of($users, $filtered)));
		}

		$row = $filtered
			->select(x()->count($filtered->all())->as('aggregate_count'))
			->fetchOne();

		self::assertSame(2, (int) ($row['aggregate_count'] ?? 0));
	}

	public function testRebindRemountsNestedExistsAndExecutesCount(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->where(x()->exists(
			$users->relatedQuery(
				$users->posts,
				function (SelectQuery $posts): void {
					$posts->where(x()->exists(
						$posts->relatedQuery(
							$posts->comments,
							fn (SelectQuery $comments) => $comments->where(x()->eq($comments->body, 'First')),
						),
					));
				},
			),
		));

		$filtered = $this->database->query($this->registry->getCollection('users'));
		foreach ($users->getConditions() as $condition) {
			$filtered->where($condition->rebind(SourceMap::of($users, $filtered)));
		}

		$row = $filtered
			->select(x()->count($filtered->all())->as('aggregate_count'))
			->fetchOne();

		self::assertSame(1, (int) ($row['aggregate_count'] ?? 0));
	}

	public function testRebindRemountsM2MExistsAndExecutesCount(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users->where(x()->exists(
			$users->relatedQuery(
				$users->roles,
				fn (SelectQuery $roles) => $roles->where(x()->eq($roles->name, 'Editor')),
			),
		));

		$filtered = $this->database->query($this->registry->getCollection('users'));
		foreach ($users->getConditions() as $condition) {
			$filtered->where($condition->rebind(SourceMap::of($users, $filtered)));
		}

		$row = $filtered
			->select(x()->count($filtered->all())->as('aggregate_count'))
			->fetchOne();

		self::assertSame(1, (int) ($row['aggregate_count'] ?? 0));
	}

	public function testRelatedQueryNotExistsAndNullableKeys(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$rows = $users
			->select($users->name)
			->where(x()->notExists(
				$users->relatedQuery(
					$users->posts,
					fn (SelectQuery $posts) => $posts->where(x()->eq($posts->published, true)),
				),
			))
			->fetchAll();

		self::assertSame([['name' => 'Linus']], $rows);

		$nullable = $this->database->query($this->registry->getCollection('users'));
		$withoutCompany = $nullable
			->select($nullable->name)
			->where(x()->notExists($nullable->relatedQuery($nullable->company)))
			->fetchAll();

		self::assertSame([['name' => 'Linus']], $withoutCompany);
	}

	public function testRelatedQueryM2MAndTargetFilter(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$rows = $users
			->select($users->name)
			->where(x()->exists(
				$users->relatedQuery(
					$users->roles,
					fn (SelectQuery $roles) => $roles->where(x()->eq($roles->name, 'Editor')),
				),
			))
			->fetchAll();

		self::assertSame([['name' => 'Ada']], $rows);
	}

	public function testRelatedQueryCompositeKeysAndNestedExists(): void
	{
		$accounts = $this->database->query($this->registry->getCollection('accounts'));
		$accountRows = $accounts
			->select($accounts->name)
			->where(x()->exists(
				$accounts->relatedQuery(
					$accounts->employees,
					fn (SelectQuery $employees) => $employees->where(x()->eq($employees->name, 'Ada')),
				),
			))
			->fetchAll();

		self::assertSame([['name' => 'Platform']], $accountRows);

		$articles = $this->database->query($this->registry->getCollection('composite_articles'));
		$tagRows = $articles
			->select($articles->title)
			->where(x()->exists(
				$articles->relatedQuery(
					$articles->tags,
					fn (SelectQuery $tags) => $tags->where(x()->eq($tags->name, 'php')),
				),
			))
			->fetchAll();

		self::assertSame([['title' => 'Joins']], $tagRows);

		$users = $this->database->query($this->registry->getCollection('users'));
		$nested = $users
			->select($users->name)
			->where(x()->exists(
				$users->relatedQuery(
					$users->posts,
					function (SelectQuery $posts): void {
						$posts->where(x()->exists(
							$posts->relatedQuery(
								$posts->comments,
								fn (SelectQuery $comments) => $comments->where(x()->eq($comments->body, 'First')),
							),
						));
					},
				),
			))
			->fetchAll();

		self::assertSame([['name' => 'Ada']], $nested);
	}

	public function testRelatedQueryDoesNotSelectOrJoinParentAndCoexistsWithLoading(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$related = $users->relatedQuery(
			$users->posts,
			fn (SelectQuery $posts) => $posts->where(x()->eq($posts->published, true)),
		);

		self::assertFalse($users->posts->isSelected());
		self::assertSame([], $users->getJoins());

		$users->posts->load();
		$rows = $users
			->select($users->name)
			->where(x()->exists($related))
			->orderBy($users->id->asc())
			->fetchAll();

		self::assertSame('Ada', $rows[0]['name']);
		self::assertCount(2, $rows[0]['posts']);
		self::assertSame('Grace', $rows[1]['name']);
		self::assertCount(1, $rows[1]['posts']);
	}

	public function testRepeatedRelatedQueryPredicatesAllocateDistinctAliases(): void
	{
		$users = $this->database->query($this->registry->getCollection('users'));
		$users
			->select($users->id)
			->where(
				x()->exists($users->relatedQuery(
					$users->posts,
					fn (SelectQuery $posts) => $posts->where(x()->eq($posts->published, true)),
				)),
				x()->exists($users->relatedQuery(
					$users->roles,
					fn (SelectQuery $roles) => $roles->where(x()->eq($roles->name, 'Admin')),
				)),
			);

		$sql = $this->compileSql($users);

		self::assertSame(2, preg_match_all('/EXISTS/i', $sql));
		self::assertMatchesRegularExpression('/"q\d+".*"q\d+"/s', $sql);
	}

	private function makeRegistry(): Registry
	{
		return $this->makeDefinitions()->build();
	}

	private function makeDefinitions(): Definitions
	{
		$definitions = new Definitions();

		$companies = $definitions->collection('companies');
		$companies->table('companies');
		$companies->field('id', 'int');
		$companies->field('name', 'string');
		$companies->field('active', 'bool');
		$companies->primaryKey('id');

		$profiles = $definitions->collection('profiles');
		$profiles->table('profiles');
		$profiles->field('id', 'int');
		$profiles->field('userId', 'int')->column('user_id');
		$profiles->field('bio', 'string');
		$profiles->primaryKey('id');

		$users = $definitions->collection('users');
		$users->table('users');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->field('companyId', 'int')->column('company_id')->nullable(true);
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('userId')->end();
		$users->belongsTo('company', 'companies')->innerKey('companyId')->outerKey('id')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('userId')->end();
		$users->relation('roles', M2MRelation::class)
			->collection('roles')
			->innerKey('id')
			->outerKey('id')
			->through('user_roles')
				->innerKey('user_id')
				->outerKey('role_id')
				->end();
		$users->relation('latestPost', FirstOfManyRelation::class)
			->collection('first_posts')
			->innerKey('id')
			->outerKey('userId')
			->orderBy(['rank' => 'asc']);
		$users->relation('latestPostMissingOrder', FirstOfManyRelation::class)
			->collection('first_posts')
			->innerKey('id')
			->outerKey('userId');
		$users->primaryKey('id');

		$usersWithScopedPosts = $definitions->collection('users_with_scoped_posts');
		$usersWithScopedPosts->table('users');
		$usersWithScopedPosts->field('id', 'int');
		$usersWithScopedPosts->field('name', 'string');
		$usersWithScopedPosts->relation('posts')->collection('posts')->innerKey('id')->outerKey('userId')->where(['published' => true]);
		$usersWithScopedPosts->primaryKey('id');

		$usersWithOrderedPosts = $definitions->collection('users_with_ordered_posts');
		$usersWithOrderedPosts->table('users');
		$usersWithOrderedPosts->field('id', 'int');
		$usersWithOrderedPosts->field('name', 'string');
		$usersWithOrderedPosts->relation('posts')->collection('posts')->innerKey('id')->outerKey('userId')->orderBy(['title' => 'asc']);
		$usersWithOrderedPosts->primaryKey('id');

		$posts = $definitions->collection('posts');
		$posts->table('posts');
		$posts->field('id', 'int');
		$posts->field('userId', 'int')->column('user_id');
		$posts->field('title', 'string');
		$posts->field('published', 'bool');
		$posts->belongsTo('author', 'users')->innerKey('userId')->outerKey('id')->end();
		$posts->hasMany('comments', 'comments')->innerKey('id')->outerKey('postId')->end();
		$posts->primaryKey('id');

		$firstPosts = $definitions->collection('first_posts');
		$firstPosts->table('first_posts');
		$firstPosts->field('id', 'int');
		$firstPosts->field('userId', 'int')->column('user_id');
		$firstPosts->field('authorId', 'int')->column('author_id');
		$firstPosts->field('title', 'string');
		$firstPosts->field('createdAt', 'string')->column('created_at');
		$firstPosts->field('rank', 'int')->hidden(true);
		$firstPosts->belongsTo('author', 'users')->innerKey('authorId')->outerKey('id')->end();
		$firstPosts->primaryKey('id');

		$comments = $definitions->collection('comments');
		$comments->table('comments');
		$comments->field('id', 'int');
		$comments->field('postId', 'int')->column('post_id');
		$comments->field('authorId', 'int')->column('author_id');
		$comments->field('body', 'string');
		$comments->belongsTo('author', 'users')->innerKey('authorId')->outerKey('id')->end();
		$comments->primaryKey('id');

		$roles = $definitions->collection('roles');
		$roles->table('roles');
		$roles->field('id', 'int');
		$roles->field('name', 'string');
		$roles->hasMany('permissions', 'permissions')->innerKey('id')->outerKey('roleId')->end();
		$roles->primaryKey('id');

		$userRoles = $definitions->collection('user_roles');
		$userRoles->table('user_roles');
		$userRoles->field('user_id', 'int');
		$userRoles->field('role_id', 'int');

		$permissions = $definitions->collection('permissions');
		$permissions->table('permissions');
		$permissions->field('id', 'int');
		$permissions->field('roleId', 'int')->column('role_id');
		$permissions->field('name', 'string');
		$permissions->primaryKey('id');

		$addresses = $definitions->collection('addresses');
		$addresses->table('addresses');
		$addresses->field('id', 'int');
		$addresses->field('city', 'string');
		$addresses->primaryKey('id');

		$orders = $definitions->collection('orders');
		$orders->table('orders');
		$orders->field('id', 'int');
		$orders->field('billingAddressId', 'int')->column('billing_address_id');
		$orders->field('shippingAddressId', 'int')->column('shipping_address_id');
		$orders->belongsTo('billingAddress', 'addresses')->innerKey('billingAddressId')->outerKey('id')->end();
		$orders->belongsTo('shippingAddress', 'addresses')->innerKey('shippingAddressId')->outerKey('id')->end();
		$orders->primaryKey('id');

		$articles = $definitions->collection('articles');
		$articles->table('articles');
		$articles->field('id', 'int');
		$articles->field('title', 'string');
		$articles->primaryKey('id');
		$articles->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('article_tag')
				->innerKey('article_id')
				->outerKey('tag_id')
				->end();

		$articlesWithScopedTags = $definitions->collection('articles_with_scoped_tags');
		$articlesWithScopedTags->table('articles');
		$articlesWithScopedTags->field('id', 'int');
		$articlesWithScopedTags->field('title', 'string');
		$articlesWithScopedTags->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('article_tag')
				->innerKey('article_id')
				->outerKey('tag_id')
				->where(['active' => true])
				->end();
		$articlesWithScopedTags->primaryKey('id');

		$tags = $definitions->collection('tags');
		$tags->table('tags');
		$tags->field('id', 'int');
		$tags->field('name', 'string');
		$tags->primaryKey('id');

		$articleTag = $definitions->collection('article_tag');
		$articleTag->table('article_tag');
		$articleTag->field('article_id', 'int');
		$articleTag->field('tag_id', 'int');

		$accounts = $definitions->collection('accounts');
		$accounts->table('accounts');
		$accounts->field('tenantId', 'int')->column('tenant_id');
		$accounts->field('id', 'int');
		$accounts->field('name', 'string');
		$accounts->hasMany('employees', 'employees')
			->innerKey(['tenantId', 'id'])
			->outerKey(['tenantId', 'accountId'])
			->end();
		$accounts->primaryKey('tenantId', 'id');

		$employees = $definitions->collection('employees');
		$employees->table('employees');
		$employees->field('tenantId', 'int')->column('tenant_id');
		$employees->field('accountId', 'int')->column('account_id');
		$employees->field('name', 'string');
		$employees->belongsTo('account', 'accounts')
			->innerKey(['tenantId', 'accountId'])
			->outerKey(['tenantId', 'id'])
			->nullable(false)
			->end();
		$employees->hasMany('badges', 'employee_badges')
			->innerKey(['tenantId', 'name'])
			->outerKey(['tenantId', 'employeeName'])
			->end();
		$employees->relation('latestBadge', FirstOfManyRelation::class)
			->collection('employee_badges')
			->innerKey(['tenantId', 'name'])
			->outerKey(['tenantId', 'employeeName'])
			->orderBy(['label' => 'desc']);
		$employees->primaryKey('tenantId', 'name');

		$employeeBadges = $definitions->collection('employee_badges');
		$employeeBadges->table('employee_badges');
		$employeeBadges->field('tenantId', 'int')->column('tenant_id');
		$employeeBadges->field('employeeName', 'string')->column('employee_name');
		$employeeBadges->field('badgeId', 'int')->column('badge_id');
		$employeeBadges->field('label', 'string');
		$employeeBadges->primaryKey('tenantId', 'employeeName', 'badgeId');

		$compositeArticles = $definitions->collection('composite_articles');
		$compositeArticles->table('composite_articles');
		$compositeArticles->field('tenantId', 'int')->column('tenant_id');
		$compositeArticles->field('slug', 'string');
		$compositeArticles->field('title', 'string');
		$compositeArticles->primaryKey('tenantId', 'slug');
		$compositeArticles->relation('tags', M2MRelation::class)
			->collection('composite_tags')
			->innerKey(['tenantId', 'slug'])
			->outerKey(['tenantId', 'slug'])
			->nullable(true)
			->through('composite_article_tag')
				->innerKey(['article_tenant_id', 'article_slug'])
				->outerKey(['tag_tenant_id', 'tag_slug'])
				->end();

		$compositeTags = $definitions->collection('composite_tags');
		$compositeTags->table('composite_tags');
		$compositeTags->field('tenantId', 'int')->column('tenant_id');
		$compositeTags->field('slug', 'string');
		$compositeTags->field('name', 'string');
		$compositeTags->primaryKey('tenantId', 'slug');

		$compositeArticleTag = $definitions->collection('composite_article_tag');
		$compositeArticleTag->table('composite_article_tag');
		$compositeArticleTag->field('article_tenant_id', 'int');
		$compositeArticleTag->field('article_slug', 'string');
		$compositeArticleTag->field('tag_tenant_id', 'int');
		$compositeArticleTag->field('tag_slug', 'string');

		$departments = $definitions->collection('departments');
		$departments->table('departments');
		$departments->field('id', 'int');
		$departments->field('companyId', 'int')->column('company_id');
		$departments->field('name', 'string');
		$departments->primaryKey('id');

		return $definitions;
	}

	private function corruptedIncompleteRelationsRegistry(): Registry
	{
		$data = $this->registry->toArray();
		$data['collections']['users_missing_keys'] = [
			'class' => Collection::class,
			'values' => [
				'table' => 'users',
				'primaryKey' => ['id'],
			],
			'fields' => [
				'id' => ['class' => Field::class, 'values' => ['type' => 'int']],
				'name' => ['class' => Field::class, 'values' => ['type' => 'string']],
			],
			'relations' => [
				'posts' => [
					'class' => HasOneRelation::class,
					'values' => ['collectionName' => 'posts'],
				],
			],
		];
		$data['collections']['articles_missing_through'] = [
			'class' => Collection::class,
			'values' => [
				'table' => 'articles',
				'primaryKey' => ['id'],
			],
			'fields' => [
				'id' => ['class' => Field::class, 'values' => ['type' => 'int']],
				'title' => ['class' => Field::class, 'values' => ['type' => 'string']],
			],
			'relations' => [
				'tags' => [
					'class' => M2MRelation::class,
					'values' => [
						'collectionName' => 'tags',
						'inner_keys' => ['id'],
						'outer_keys' => ['id'],
					],
				],
			],
		];

		return Registry::fromArray($data);
	}

	private function seedDatabase(): void
	{
		$pdo = $this->pdo;
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

		$pdo->exec('CREATE TABLE companies (id INTEGER PRIMARY KEY, name TEXT, active INTEGER)');
		$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, company_id INTEGER NULL)');
		$pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT, published INTEGER)');
		$pdo->exec('CREATE TABLE first_posts (id INTEGER PRIMARY KEY, user_id INTEGER, author_id INTEGER, title TEXT, created_at TEXT, rank INTEGER)');
		$pdo->exec('CREATE TABLE comments (id INTEGER PRIMARY KEY, post_id INTEGER, author_id INTEGER, body TEXT)');
		$pdo->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT)');
		$pdo->exec('CREATE TABLE user_roles (user_id INTEGER, role_id INTEGER)');
		$pdo->exec('CREATE TABLE permissions (id INTEGER PRIMARY KEY, role_id INTEGER, name TEXT)');
		$pdo->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY, user_id INTEGER, bio TEXT)');
		$pdo->exec('CREATE TABLE addresses (id INTEGER PRIMARY KEY, city TEXT)');
		$pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, billing_address_id INTEGER, shipping_address_id INTEGER)');
		$pdo->exec('CREATE TABLE articles (id INTEGER PRIMARY KEY, title TEXT)');
		$pdo->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT)');
		$pdo->exec('CREATE TABLE article_tag (article_id INTEGER, tag_id INTEGER)');
		$pdo->exec('CREATE TABLE accounts (tenant_id INTEGER, id INTEGER, name TEXT, PRIMARY KEY (tenant_id, id))');
		$pdo->exec('CREATE TABLE employees (tenant_id INTEGER, account_id INTEGER, name TEXT, PRIMARY KEY (tenant_id, name))');
		$pdo->exec('CREATE TABLE employee_badges (tenant_id INTEGER, employee_name TEXT, badge_id INTEGER, label TEXT, PRIMARY KEY (tenant_id, employee_name, badge_id))');
		$pdo->exec('CREATE TABLE composite_articles (tenant_id INTEGER, slug TEXT, title TEXT, PRIMARY KEY (tenant_id, slug))');
		$pdo->exec('CREATE TABLE composite_tags (tenant_id INTEGER, slug TEXT, name TEXT, PRIMARY KEY (tenant_id, slug))');
		$pdo->exec('CREATE TABLE composite_article_tag (article_tenant_id INTEGER, article_slug TEXT, tag_tenant_id INTEGER, tag_slug TEXT)');
		$pdo->exec('CREATE TABLE departments (id INTEGER PRIMARY KEY, company_id INTEGER, name TEXT)');

		$pdo->exec("INSERT INTO companies (id, name, active) VALUES (1, 'Acme', 1), (2, 'Dormant', 0)");
		$pdo->exec("INSERT INTO users (id, name, company_id) VALUES (1, 'Ada', 1), (2, 'Grace', 1), (3, 'Linus', NULL)");
		$pdo->exec("INSERT INTO posts (id, user_id, title, published) VALUES (1, 1, 'Hello', 1), (2, 1, 'World', 0), (3, 2, 'Graph', 1)");
		$pdo->exec("INSERT INTO first_posts (id, user_id, author_id, title, created_at, rank) VALUES (10, 1, 1, 'Zulu', '2026-06-24 10:00:00', 2), (12, 1, 1, 'Alpha', '2026-06-24 11:00:00', 1), (11, 1, 2, 'Alpha', '2026-06-24 12:00:00', 1), (20, 2, 2, 'Beta', '2026-06-24 13:00:00', 1)");
		$pdo->exec("INSERT INTO comments (id, post_id, author_id, body) VALUES (1, 1, 1, 'First'), (2, 2, 2, 'Second'), (3, 3, 1, 'Third')");
		$pdo->exec("INSERT INTO roles (id, name) VALUES (10, 'Admin'), (11, 'Editor')");
		$pdo->exec('INSERT INTO user_roles (user_id, role_id) VALUES (1, 10), (1, 11), (2, 10)');
		$pdo->exec("INSERT INTO permissions (id, role_id, name) VALUES (100, 10, 'manage_users'), (101, 10, 'deploy'), (102, 11, 'edit_content')");
		$pdo->exec("INSERT INTO profiles (id, user_id, bio) VALUES (1, 1, 'Mathematician'), (2, 2, 'Compiler pioneer')");
		$pdo->exec("INSERT INTO addresses (id, city) VALUES (1, 'Sao Paulo'), (2, 'Rio')");
		$pdo->exec("INSERT INTO orders (id, billing_address_id, shipping_address_id) VALUES (1, 1, 2), (2, 2, 1)");
		$pdo->exec("INSERT INTO articles (id, title) VALUES (1, 'Joins'), (2, 'SQLite')");
		$pdo->exec("INSERT INTO tags (id, name) VALUES (1, 'php'), (2, 'orm'), (3, 'sqlite')");
		$pdo->exec('INSERT INTO article_tag (article_id, tag_id) VALUES (1, 1), (1, 2), (2, 3)');
		$pdo->exec("INSERT INTO accounts (tenant_id, id, name) VALUES (1, 10, 'Platform'), (2, 20, 'Infra')");
		$pdo->exec("INSERT INTO employees (tenant_id, account_id, name) VALUES (1, 10, 'Ada'), (1, 10, 'Grace'), (2, 20, 'Linus')");
		$pdo->exec("INSERT INTO employee_badges (tenant_id, employee_name, badge_id, label) VALUES (1, 'Ada', 2, 'Core'), (1, 'Ada', 1, 'Core'), (1, 'Ada', 3, 'Archive'), (1, 'Grace', 1, 'Compiler'), (2, 'Linus', 1, 'Kernel')");
		$pdo->exec("INSERT INTO composite_articles (tenant_id, slug, title) VALUES (1, 'joins', 'Joins'), (1, 'lonely', 'Lonely')");
		$pdo->exec("INSERT INTO composite_tags (tenant_id, slug, name) VALUES (1, 'php', 'php'), (1, 'orm', 'orm')");
		$pdo->exec("INSERT INTO composite_article_tag (article_tenant_id, article_slug, tag_tenant_id, tag_slug) VALUES (1, 'joins', 1, 'php'), (1, 'joins', 1, 'orm')");
		$pdo->exec("INSERT INTO departments (id, company_id, name) VALUES (1, 1, 'Engineering'), (2, 2, 'Archive')");
	}

	private function compileSql(SelectQuery $query): string
	{
		[$builder] = (new SelectTranslator(Database::fromPdo($this->pdo), ConversionGateway::createDefault()))->translate($query);

		return $builder->toSql()->sql();
	}
}

final class RecordingQueryExecutor implements QueryExecutorInterface
{
	/**
	 * @var list<string>
	 */
	private array $derivedSql = [];

	/**
	 * @param callable(SelectQuery): string $compileSql
	 */
	public function __construct(
		private readonly QueryExecutorInterface $inner,
		private readonly Closure $compileSql,
	) {
	}

	public function fetchAll(SelectQuery $query): array
	{
		if ($query->getFrom() instanceof DerivedSelectQuery) {
			$this->derivedSql[] = ($this->compileSql)($query);
		}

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

	/**
	 * @return list<string>
	 */
	public function derivedSql(): array
	{
		return $this->derivedSql;
	}
}

final class CountingQueryExecutor implements QueryExecutorInterface
{
	private int $fetchAllCount = 0;

	public function __construct(
		private readonly QueryExecutorInterface $inner,
	) {
	}

	public function fetchAll(SelectQuery $query): array
	{
		$this->fetchAllCount++;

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

	public function fetchAllCount(): int
	{
		return $this->fetchAllCount;
	}
}

final class FirstOfManyFallbackExecutor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		if ($query->getFrom() instanceof DerivedSelectQuery) {
			throw UnsupportedQueryException::forQuery(
				$query,
				'FirstOfMany windowed loading requires subquery-source and window-expression support from the query executor',
			);
		}

		$rows = match ($query->getCollection()->getName()) {
			'users' => [
				['id' => 1, 'name' => 'Ada'],
				['id' => 2, 'name' => 'Grace'],
				['id' => 3, 'name' => 'Linus'],
			],
			'first_posts' => [
				['id' => 11, 'userId' => 1, 'title' => 'Alpha'],
				['id' => 12, 'userId' => 1, 'title' => 'Alpha'],
				['id' => 10, 'userId' => 1, 'title' => 'Zulu'],
				['id' => 20, 'userId' => 2, 'title' => 'Beta'],
			],
			default => [],
		};

		return StubQueryRowProjector::projectAll($query, $rows);
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		return $this->fetchAll($query)[0] ?? null;
	}

	public function iterate(SelectQuery $query): iterable
	{
		return $this->fetchAll($query);
	}
}
