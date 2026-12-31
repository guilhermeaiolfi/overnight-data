<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query;

use Closure;
use LogicException;
use ON\Data\Database\Query\SelectExecutor;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Relation\FetchColumns;
use ON\Data\Query\Relation\FetchMapping;
use ON\Data\Query\Relation\Load;
use ON\Data\Query\Relation\Loader\AbstractLoader;
use ON\Data\Query\Relation\Loader\BelongsToLoader;
use ON\Data\Query\Relation\Loader\HasManyLoader;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\Relation\RelationLoadBranch;
use ON\Data\Query\Relation\RootLoadBranch;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Data\Record\Record;
use ON\Data\Record\RelationCoverage;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\ON\Data\Support\StubQueryRowProjector;
use WeakReference;

final class LoadRuntimeLifecycleTest extends TestCase
{
	protected function tearDown(): void
	{
		LifecycleEvents::$events = [];
		LifecycleEvents::$referenceSnapshots = [];
		LifecycleEvents::$attachmentModes = [];
		LifecycleEvents::$plannedRootColumns = [];
		LifecycleEvents::$branches = [];
		LifecycleEvents::$columnSnapshots = [];
		LifecycleEvents::$requiredSnapshots = [];
		LifecycleEvents::$querySnapshots = [];
		LifecycleEvents::$ownerSnapshots = [];
		LifecycleEvents::$extractSnapshot = null;
		LifecycleEvents::$crossFetchHook = null;
		LifecycleEvents::$crossFetchError = null;
		LifecycleEvents::$retainedSaved = null;
		LifecycleEvents::$retainedBatch = null;
		LifecycleEvents::$retainedRecord = null;
		LifecycleEvents::$retainedLoads = [];
	}

	public function testLoadDataRunsAfterParentRowsAreIngested(): void
	{
		$users = new SelectQuery($this->makeBasicRegistry(LifecycleRecordingLoader::class)->getCollection('users'), new LifecycleExecutor());
		$users->posts->separate();

		$users->fetchAll();

		self::assertSame(['load:posts', 'loadData:posts'], LifecycleEvents::$events);
		self::assertSame([1], LifecycleEvents::$referenceSnapshots[0]);
	}

	public function testDescendantRequiredFieldsArePresentInParentBranchColumns(): void
	{
		$users = new SelectQuery($this->makeNestedRegistry()->getCollection('users'), new NestedLifecycleExecutor());
		$users->posts->author->separate();
		$users->fetchAll();

		$columns = array_keys(LifecycleEvents::$columnSnapshots['posts']);
		sort($columns);

		self::assertSame(['authorId', 'id', 'title', 'userId'], $columns);
	}

	public function testFetchMappingPlansPublicAndRequiredColumnsWithoutDuplicates(): void
	{
		$executor = new LifecycleExecutor();
		$users = new SelectQuery($this->makeBasicRegistry(ExecutingLifecycleLoader::class)->getCollection('users'), $executor);
		$users->posts->select('title');
		$runtime = new LoadRuntime($users, $executor, $users->getRepresentationSchema());

		self::assertSame([[
			'id' => 1, 'name' => 'Ada',
			'posts' => [['title' => 'Hello']],
		]], $runtime->fetchAll());

		$mapping = $runtime->getFetchMapping();
		self::assertInstanceOf(FetchMapping::class, $mapping);
		$postColumns = LifecycleEvents::$columnSnapshots['posts'];
		self::assertSame(['title', 'id', 'userId'], array_keys($postColumns));
		$id = $postColumns['id'];
		$title = $postColumns['title'];
		$userId = $postColumns['userId'];
		self::assertSame(['title' => null, 'id' => 10, 'userId' => 1], LifecycleEvents::$extractSnapshot);
		$columns = new FetchColumns();
		$columns->bindField('id', $id);
		$columns->bindField('title', $title);
		self::assertSame(['id' => 10], $columns->extract([$id => 10])[0]);
		self::assertSame(['id' => 10, 'title' => null], $columns->extract([$id => 10, $title => null])[0]);
		self::assertCount(3, $mapping->getExpressionsForQuery(LifecycleEvents::$querySnapshots['posts']));
	}

	public function testRequiredFieldsRejectMissingAliasesEvenWhenTheLogicalNameIsPresent(): void
	{
		$columns = new FetchColumns();
		$columns->bindField('id', 'c1');
		self::assertSame([['id' => 1], []], $columns->extractRequired(['c1' => 1]));
		$columns->bindField('title', 'c2');
		self::assertSame([['id' => 1, 'title' => null], []], $columns->extractRequired(['c1' => 1, 'c2' => null]));
		$this->expectException(LoadRuntimeException::class);
		$this->expectExceptionMessage('"title"');
		$columns->extractRequired(['c1' => 1, 'title' => 'unplanned']);
	}

	public function testBranchFieldsAndRepeatedFlatProjectionsOccupyDistinctDestinations(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('c0', 'string')->column('label');
		$users->field('companyId', 'int')->column('company_id');
		$users->belongsTo('company', 'companies')->innerKey('companyId')->outerKey('id');
		$company = $definitions->collection('companies')->primaryKey('id');
		$company->field('id', 'int');
		$company->field('name', 'string');
		$query = new SelectQuery($definitions->build()->getCollection('users'));
		$query->select($query->company->name->as('details.name'), $query->company->name->as('employer'), 'c0', 'id');
		$branch = new RootLoadBranch($query);
		$mapping = new FetchMapping();
		$mapping->planBranch($branch, $query->getRepresentationSchema());
		$columns = $mapping->getColumns($branch);
		$alias = $columns->getProjectionAlias('details.name');
		self::assertSame('c0', $alias);
		self::assertSame($alias, $columns->getProjectionAlias('employer'));
		self::assertSame(['c0', 'id'], array_keys($branch->getColumns()));
		$row = [$branch->getColumns()['c0'] => 'Ada', $branch->getColumns()['id'] => 7, 'other' => 'ignored'];
		$fields = ['c0' => 'Ada', 'id' => 7];
		self::assertSame([$fields, []], $columns->extract($row));
		self::assertSame($fields, $columns->extract($row + [$alias => 'Acme'])[0]);
		self::assertSame([$fields, ['c0' => null]], $columns->extractRequired($row + [$alias => null]));
		self::assertSame([$fields, ['c0' => 'Acme']], $columns->extractRequired($row + [$alias => 'Acme']));
		$this->expectException(LoadRuntimeException::class);
		$this->expectExceptionMessage('"details.name"');
		$columns->extractRequired($row);
	}

	public function testIntermediateSourceUsesItsOwnColumnsEvenWhenLogicalFieldsOverlap(): void
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('links')->innerKey('post')->outerKey('tag')->expose('position');
		$definitions->collection('tags')->primaryKey('id')->field('id', 'int');
		$links = $definitions->collection('links')->primaryKey('id');
		$links->field('id', 'int');
		$links->field('post', 'int');
		$links->field('tag', 'int');
		$links->field('position', 'int');
		$registry = $definitions->build();
		$query = new SelectQuery($registry->getCollection('posts'));
		$tags = $query->tags;
		$tags->select('id', $tags->position->as('rank'));
		$schema = $query->getRepresentationSchema()->getRelation('tags')->getRelatedSchema();
		$runtime = new LoadRuntime($query, new LifecycleExecutor());
		$mapping = $runtime->getFetchMapping();
		$branch = new RelationLoadBranch($tags, new RootLoadBranch($query), $tags->getLoader(), $mapping);
		self::assertSame($tags, $branch->getSelectionOptions());
		self::assertSame($tags, $branch->getResult()->getSelection());
		self::assertNull($branch->getResult()->getSelectionOptions());
		$branch->getResult()->setRepresentationSchema($schema);
		$target = new SelectQuery($tags->getCollection());
		$mapping->bind($branch, $target->join($registry->getCollection('links')));
		$mapping->bind($branch->getResult(), $target);
		$branch->requireFields(['id', 'post', 'tag']);
		$mapping->planBranch($branch->getResult(), $schema);
		$mapping->planRequiredFields($branch);
		$columns = $branch->getColumns();
		self::assertSame('links', $branch->getCollection()->getName());
		self::assertSame($tags->getRelationPath()->steps[1], $branch->getResult()->getRelation());
		$values = ['id' => 55, 'post' => 9, 'tag' => 4, 'position' => 3];
		$row = [$branch->getResult()->getColumns()['id'] => 4];
		foreach ($values as $name => $value) {
			$row[$columns[$name]] = $value;
		}
		self::assertCount(5, $mapping->getExpressionsForQuery($target));
		self::assertSame(['id' => 4], $mapping->getColumns($branch->getResult())->extract($row)[0]);
		self::assertEquals($values, $mapping->getColumns($branch)->extract($row)[0]);

		$this->expectException(RelationLoaderException::class);
		$mapping->bind($branch, $target->join($registry->getCollection('posts')));
	}

	public function testLoadRuntimeKeepsImplicitIdentitiesOffPublicRows(): void
	{
		$executor = new LifecycleExecutor();
		$users = new SelectQuery($this->makeBasicRegistry(ExecutingLifecycleLoader::class)->getCollection('users'), $executor);
		$users->select($users->name);
		$users->posts->select('title')->separate();
		$runtime = new LoadRuntime($users, $executor, $users->getRepresentationSchema(), managed: true);
		$roots = [];
		$rows = $runtime->fetchRows(false, $roots);
		self::assertSame([], $roots);
		$public = iterator_to_array($rows);
		self::assertSame([['name' => 'Ada', 'posts' => [['title' => 'Hello']]]], $public);
		self::assertSame(1, $roots[0]->getRootRecord()->get('id'));
		self::assertSame(10, $roots[0]->getRelation('posts')->getChild(0)->getRootRecord()->get('id'));
		$runtime->releaseSelections();
	}

	public function testLoadExposesOwnerHelpersWithoutParentHandle(): void
	{
		$users = new SelectQuery($this->makeBasicRegistry(LifecycleRecordingLoader::class)->getCollection('users'), new LifecycleExecutor());
		$users->posts->separate();
		$users->fetchAll();
		$branch = LifecycleEvents::$branches['posts'];

		self::assertInstanceOf(Load::class, $branch);
		self::assertFalse(method_exists($branch, 'getParent'));
		self::assertSame('users', LifecycleEvents::$ownerSnapshots['posts'][0]->collection->getName());
	}

	public function testCompositePrimaryKeyDeduplicationStillWorksWhenPublicKeyFieldsAreOmitted(): void
	{
		$employees = new SelectQuery($this->makeCompositeDedupRegistry()->getCollection('employees'), new CompositeDedupExecutor());
		$employees->badges->select('label');
		$employees->select($employees->accountId);

		self::assertSame([
			[
				'accountId' => 10,
				'badges' => [
					['label' => 'Core'],
				],
			],
			[
				'accountId' => 10,
				'badges' => [
					['label' => 'Core'],
				],
			],
			[
				'accountId' => 20,
				'badges' => [['label' => 'Ops']],
			],
		], $employees->fetchAll());
	}

	public function testRootFieldsRequiredDuringPlanningArePresentBeforeExecution(): void
	{
		$executor = new LifecycleExecutor();
		$users = new SelectQuery($this->makeRootRequirementRegistry()->getCollection('users'), $executor);
		$users->posts->separate();
		$users->select($users->name);
		$runtime = new LoadRuntime($users, $executor, $users->getRepresentationSchema());
		$runtime->fetchAll();
		$rootExpressions = array_map(
			static fn ($expression): string => $expression->getSelectionKey(),
			$runtime->getFetchMapping()->getExpressionsForQuery($users),
		);

		self::assertContains('name', $rootExpressions);
		self::assertContains('name', LifecycleEvents::$plannedRootColumns);
		self::assertSame([['Ada']], LifecycleEvents::$referenceSnapshots);
	}

	public function testFetchSuppliesRepresentationSchemaToLoaderBranches(): void
	{
		$users = new SelectQuery($this->makeBasicRegistry(LifecycleRecordingLoader::class)->getCollection('users'), new LifecycleExecutor());
		$users->posts->separate();
		$users->select($users->name);
		$users->fetchAll();
		$schema = $users->getFetchSchema();
		$posts = LifecycleEvents::$branches['posts'];

		self::assertNotNull($schema);
		self::assertTrue($schema->hasRelation('posts'));
		self::assertContains('id', LifecycleEvents::$requiredSnapshots['posts']);
		self::assertFalse(method_exists($posts, 'getRepresentationSchema'));
	}

	public function testExplicitRootFieldRemainsPublicWhilePrimaryKeyStaysInternal(): void
	{
		$users = new SelectQuery($this->makeBasicRegistry(ExecutingLifecycleLoader::class)->getCollection('users'), new ExplicitRootSelectionExecutor());
		$users->posts->separate();
		$users->select($users->name);

		self::assertSame([[
			'name' => 'Ada',
			'posts' => [
				['id' => 10, 'userId' => 1, 'title' => 'Hello'],
			],
		]], $users->fetchAll());
	}

	public function testExplicitRootAliasedFieldIsPublicUnderItsAlias(): void
	{
		$users = new SelectQuery($this->makeBasicRegistry(ExecutingLifecycleLoader::class)->getCollection('users'), new AliasedRootSelectionExecutor());
		$users->posts->separate();
		$users->select($users->name->as('title'));

		self::assertSame([[
			'title' => 'Ada',
			'posts' => [
				['id' => 10, 'userId' => 1, 'title' => 'Hello'],
			],
		]], $users->fetchAll());
	}

	public function testReadOnlyAliasOnlyFetchSkipsSchemaAndAssembly(): void
	{
		$users = new SelectQuery(
			$this->makeBasicRegistry(ExecutingLifecycleLoader::class)->getCollection('users'),
			new AliasOnlyRootExecutor(),
		);
		$users->select($users->name->as('displayName'));

		self::assertFalse($users->needsRowAssemble());
		self::assertSame([['displayName' => 'Ada']], $users->fetchAll());
		self::assertNull($users->getFetchSchema());
	}

	public function testRootStringFieldsUseThePlainQueryPath(): void
	{
		$users = new SelectQuery($this->makeBasicRegistry(ExecutingLifecycleLoader::class)->getCollection('users'), new LifecycleExecutor());
		$users->select('id', 'name');
		self::assertFalse($users->needsRowAssemble());
		self::assertSame([['id' => 1, 'name' => 'Ada']], $users->fetchAll());
		self::assertNull($users->getFetchSchema());
	}

	public function testPlainOwnFieldFetchSkipsPlaceSchemaCompile(): void
	{
		$users = new SelectQuery(
			$this->makeBasicRegistry(ExecutingLifecycleLoader::class)->getCollection('users'),
			new LifecycleExecutor(),
		);
		$users->select($users->name);

		self::assertFalse($users->needsRowAssemble());
		$users->fetchAll();
		self::assertNull($users->getFetchSchema());
	}

	public function testAssembleWithoutPlaceSchemaFailsLoudly(): void
	{
		$users = new SelectQuery(
			$this->makeBasicRegistry(ExecutingLifecycleLoader::class)->getCollection('users'),
			new AliasOnlyRootExecutor(),
		);
		$users->select($users->name->as('displayName'));
		$users->posts->select('title')->separate();

		$runtime = new LoadRuntime($users, new AliasOnlyRootExecutor(), null);

		$this->expectException(LoadRuntimeException::class);
		$this->expectExceptionMessage('compiled RepresentationSchema');
		$runtime->fetchAll();
	}

	public function testDefaultVisibleRootFieldsRemainPublicWhenNoExplicitRootFieldsAreSelected(): void
	{
		$users = new SelectQuery($this->makeBasicRegistry(ExecutingLifecycleLoader::class)->getCollection('users'), new LifecycleExecutor());
		$users->posts->separate();

		self::assertSame([[
			'id' => 1,
			'name' => 'Ada',
			'posts' => [
				['id' => 10, 'userId' => 1, 'title' => 'Hello'],
			],
		]], $users->fetchAll());
	}

	public function testInternalRootRequiredFieldsAreSelectedButDoNotLeakIntoPublicOutput(): void
	{
		$executor = new HiddenRootRequirementExecutor();
		$users = new SelectQuery($this->makeHiddenRootRequirementRegistry()->getCollection('users'), $executor);
		$users->posts->separate();
		$runtime = new LoadRuntime($users, $executor, $users->getRepresentationSchema());
		self::assertSame([[
			'id' => 1,
			'name' => 'Ada',
			'posts' => [],
		]], $runtime->fetchAll());
		$rootExpressions = array_map(
			static fn ($expression): string => $expression->getSelectionKey(),
			$runtime->getFetchMapping()->getExpressionsForQuery($users),
		);
		self::assertContains('secret', $rootExpressions);
		self::assertSame(['secret'], LifecycleEvents::$plannedRootColumns);
		self::assertSame([['shh']], LifecycleEvents::$referenceSnapshots);
	}

	public function testRootFieldRequirementsReuseExistingOwnFieldColumnInFetchMapping(): void
	{
		$executor = new AliasedRootSelectionExecutor();
		$users = new SelectQuery($this->makeRootRequirementRegistry()->getCollection('users'), $executor);
		$users->posts->separate();
		$users->select($users->name->as('title'));
		$runtime = new LoadRuntime($users, $executor, $users->getRepresentationSchema());
		$rows = $runtime->fetchAll();
		$rootExpressions = array_map(
			static fn ($expression): string => $expression->getSelectionKey(),
			$runtime->getFetchMapping()->getExpressionsForQuery($users),
		);

		self::assertSame(['c0' => 'name', 'c4' => 'id'], $rootExpressions);
		self::assertSame(['name'], LifecycleEvents::$plannedRootColumns);
		self::assertSame([['Ada']], LifecycleEvents::$referenceSnapshots);
		self::assertSame([[
			'title' => 'Ada',
			'posts' => [],
		]], $rows);
	}

	public function testJoinedAndLinkedAttachmentsBothPopulatePublicOutput(): void
	{
		$users = new SelectQuery($this->makeMixedAttachmentRegistry()->getCollection('users'), new MixedAttachmentExecutor());
		$users->profile->separate();
		$users->posts->separate();
		$rows = $users->fetchAll();

		self::assertSame([
			'profile' => true,
			'posts' => false,
		], LifecycleEvents::$attachmentModes);
		self::assertSame([50], LifecycleEvents::$referenceSnapshots);
		self::assertSame([[
			'id' => 1,
			'name' => 'Ada',
			'userId' => 1,
			'profile' => ['id' => 50, 'userId' => 1, 'bio' => 'Bio'],
			'posts' => [['id' => 10, 'userId' => 1, 'title' => 'Hello']],
		]], $rows);
	}

	public function testHasManyRejectsJoinStrategyOverrideDuringRuntimePlanning(): void
	{
		$executor = $this->createMock(QueryExecutorInterface::class);
		$executor->expects(self::never())->method('fetchAll');
		$users = new SelectQuery($this->makeBasicRegistry(HasManyLoader::class)->getCollection('users'), $executor);
		$users->posts->join();

		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('Joined relation loading is not implemented');

		$users->fetchAll();
	}

	public function testNestedCustomLoadersAttachJoinedAndLinkedChildren(): void
	{
		$users = new SelectQuery($this->makeNestedAttachmentRegistry()->getCollection('users'), new NestedAttachmentExecutor());
		$users->posts->select('id', 'userId', 'authorId', 'title', 'postId');
		$users->posts->author->select('id', 'name')->separate();
		$users->posts->comments->separate();
		self::assertSame([[
			'id' => 1, 'name' => 'Ada',
			'posts' => [[
				'id' => 10, 'userId' => 1, 'authorId' => 7, 'title' => 'Hello', 'postId' => 10,
				'author' => ['id' => 7, 'name' => 'Ana'],
				'comments' => [['id' => 100, 'postId' => 10, 'body' => 'Hi']],
			]],
		]], $users->fetchAll());
	}

	public function testSynchronousMultiPassLoadDataCompletesBeforeChildBranchesRun(): void
	{
		$users = new SelectQuery($this->makeMultiPassBoundaryRegistry()->getCollection('users'), new MultiPassBoundaryExecutor());
		$users->posts->comments->separate();

		$users->fetchAll();

		self::assertSame([
			'load:posts',
			'load:comments',
			'loadPivot:posts:start',
			'loadPivot:posts:after-execute',
			'loadTargets:posts',
			'loadData:comments',
		], LifecycleEvents::$events);
	}

	public function testDynamicCustomLoaderCanLoadWithoutStaticQueryContext(): void
	{
		$users = new SelectQuery($this->makeBasicRegistry(DynamicDeferredPostsLoader::class)->getCollection('users'), new LifecycleExecutor());
		$users->posts->select('title')->separate();

		self::assertSame([[
			'id' => 1,
			'name' => 'Ada',
			'posts' => [['title' => 'Dynamic Hello']],
		]], $users->fetchAll());
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testPlainLoaderCanRunSelectQueryDirectlyAndFeedASqlDescendant(): void
	{
		$registry = $this->makeDynamicDescendantRegistry(DynamicDeferredPostsLoader::class);
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql("INSERT INTO users VALUES (1, 'Ada'), (2, 'Grace')");
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, userId INTEGER, authorId INTEGER, title TEXT)');
		$db->sql("INSERT INTO posts VALUES (10, 1, 7, 'Hello'), (11, 3, 8, 'Unrelated')");
		$db->sql('CREATE TABLE authors (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql("INSERT INTO authors VALUES (7, 'Ana')");
		$query = new SelectQuery($registry->getCollection('users'), new SelectExecutor($db));
		$query->select('id');
		$query->posts->select($query->posts->title->as('headline'))->author->select('name');

		self::assertSame(['id' => 1, 'posts' => [
			['headline' => 'Dynamic Hello', 'author' => ['name' => 'Ana']],
		]], $query->fetchOne(1));
		self::assertSame(['id' => 2, 'posts' => []], $query->fetchOne(2));
		self::assertNull($query->fetchOne(3));

		$query->detach();
		$runtime = new LoadRuntime($query, new SelectExecutor($db), $query->getRepresentationSchema());
		self::assertSame(['Dynamic Hello'], array_column($runtime->fetchAll()[0]['posts'], 'headline'));
		self::assertFalse($query->isExecutable());
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testCustomPostsQueryKeepsTheCallersFieldsFiltersOrderAndPagePerOwner(): void
	{
		$registry = $this->makeDynamicDescendantRegistry(PublishedPosts::class);
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql("INSERT INTO users VALUES (1, 'Ada'), (2, 'Grace'), (3, 'Lin')");
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, userId INTEGER, authorId INTEGER, title TEXT, published INTEGER)');
		$db->sql(<<<'SQL'
			INSERT INTO posts VALUES
				(10, 1, 7, 'Older', 1), (11, 1, 7, 'First', 1), (12, 1, 7, 'Draft', 0),
				(20, 2, 8, 'Earlier', 1), (21, 2, 8, 'Second', 1), (22, 3, 8, 'Hidden', 0),
				(30, 1, 7, 'Outside filter', 1)
			SQL);
		$db->sql('CREATE TABLE authors (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql("INSERT INTO authors VALUES (7, 'Ana'), (8, 'Bea')");

		$users = new SelectQuery($registry->getCollection('users'), new SelectExecutor($db));
		$users->select('id')->orderBy($users->id->asc());
		$posts = $users->posts;
		$posts->select($posts->title->as('headline'))->author->select('name');
		$posts->where($posts->id->lt(30))->orderBy($posts->id->desc())->limit(1);

		self::assertSame([
			['id' => 1, 'posts' => [['headline' => 'First', 'author' => ['name' => 'Ana']]]],
			['id' => 2, 'posts' => [['headline' => 'Second', 'author' => ['name' => 'Bea']]]],
			['id' => 3, 'posts' => []],
		], $users->fetchAll());
		$posts->offset(1);
		self::assertSame([['headline' => 'Older', 'author' => ['name' => 'Ana']]], $users->fetchOne(1)['posts']);
	}

	public function testCustomRowsUseLogicalInputsForAliasesAndLoadedSqlChildren(): void
	{
		$users = new SelectQuery(
			$this->makeDynamicDescendantRegistry(DirectAttachDynamicPostsLoader::class)->getCollection('users'),
			new DynamicDescendantExecutor(),
		);
		$posts = $users->posts;
		$posts->select($posts->title->as('post.title'), $posts->author->name->as('by'));
		$posts->author->select('name');
		$posts->comments->select('body');

		$rows = $users->fetchAll();
		self::assertContains('title', LifecycleEvents::$requiredSnapshots['posts']);
		self::assertContains('authorId', LifecycleEvents::$requiredSnapshots['posts']);
		self::assertSame([
			'post' => ['title' => 'Dynamic Hello'],
			'by' => 'Ana',
			'author' => ['name' => 'Ana'],
			'comments' => [['body' => 'Hi']],
		], $rows[0]['posts'][0]);
		self::assertSame($rows[0]['posts'], $rows[1]['posts']);
	}

	public function testQuerylessLoaderCannotSilentlyIgnoreExplicitJoin(): void
	{
		$users = new SelectQuery(
			$this->makeDynamicDescendantRegistry(DirectAttachDynamicPostsLoader::class)->getCollection('users'),
			new DynamicDescendantExecutor(),
		);
		$users->posts->select('title')->join();
		$this->expectException(RelationLoaderException::class);
		$users->fetchAll();
	}

	public function testDynamicLoaderAttachChildRegistersAndDeduplicatesRecordsForSeparateDescendants(): void
	{
		$registry = $this->makeDynamicDescendantRegistry(DirectAttachDynamicPostsLoader::class);
		$executor = new DynamicDescendantExecutor();
		$users = new SelectQuery($registry->getCollection('users'), $executor);
		$users->posts->select('title');
		$users->posts->comments->select('body');
		$runtime = new LoadRuntime($users, $executor, $users->getRepresentationSchema(), managed: true);
		$roots = [];
		$rows = iterator_to_array($runtime->fetchRows(false, $roots));
		self::assertSame(
			$roots[0]->getRelation('posts')->getChild(0)->getRootRecord(),
			$roots[1]->getRelation('posts')->getChild(0)->getRootRecord(),
		);
		self::assertSame([
			[
				'id' => 1,
				'name' => 'Ada',
				'posts' => [[
					'title' => 'Dynamic Hello',
					'comments' => [['body' => 'Hi']],
				]],
			],
			[
				'id' => 2,
				'name' => 'Grace',
				'posts' => [[
					'title' => 'Dynamic Hello',
					'comments' => [['body' => 'Hi']],
				]],
			],
		], $rows);
	}

	public function testCustomOwnerBindingKeepsThePrivateKeysForSqlChildren(): void
	{
		$registry = $this->makeDynamicDescendantRegistry(DirectAttachDynamicPostsLoader::class);
		$executor = new DynamicDescendantExecutor();
		$query = new SelectQuery($registry->getCollection('users'), $executor);
		$query->posts->select('title')->author->select('name');
		$runtime = new LoadRuntime($query, $executor, $query->getRepresentationSchema(), managed: true);
		$roots = [];
		$rows = iterator_to_array($runtime->fetchRows(false, $roots));
		self::assertSame('Ana', $rows[0]['posts'][0]['author']['name']);
		$post = $roots[0]->getRelation('posts')->getChild(0)->getRootRecord();
		self::assertSame(7, $post->get('authorId'));
	}

	public function testFixedCustomSqlRelationReceivesHiddenIdentityAndDeclaredKeys(): void
	{
		$defs = new Definitions();
		$users = $defs->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->relation('posts', SharedPostsRelation::class)->collection('posts')
			->innerKey('id')->outerKey('userId')->metadata('query.loader', HasManyLoader::class);
		$posts = $defs->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('userId', 'int');
		$posts->field('title', 'string');
		$query = new SelectQuery($defs->build()->getCollection('users'), new LifecycleExecutor());
		$query->posts->select('title');
		self::assertSame([['title' => 'Hello']], $query->fetchAll()[0]['posts']);
	}

	#[TestWith(['coverage', 'Foreign owner'])]
	#[TestWith(['resolve', 'Foreign owner'])]
	#[TestWith(['owner', 'Foreign owner'])]
	#[TestWith(['target', 'Foreign target'])]
	public function testExecutionHandlesCannotCrossFetches(string $handle, string $reason): void
	{
		$query = new SelectQuery($this->makeBasicRegistry(ExecutingLifecycleLoader::class)->getCollection('users'), new LifecycleExecutor());
		$query->posts->select('title');
		if ($handle === 'coverage' || $handle === 'resolve') {
			$query->fetchAll();
			$previousOwner = LifecycleEvents::$ownerSnapshots['posts'][0];
			LifecycleEvents::$crossFetchHook = static function (Load $current) use ($handle, $previousOwner): void {
				if ($handle === 'coverage') {
					$current->setCoverage(RelationCoverage::Full, $previousOwner);
				} else {
					$current->resolve($previousOwner);
				}
			};

			try {
				$query->fetchAll();
				self::fail('Expected cross-fetch handle usage to fail.');
			} catch (RelationLoaderException $error) {
				self::assertStringContainsString($reason, $error->getMessage());
			}

			return;
		}
		$runtime = new LoadRuntime($query, new LifecycleExecutor());
		$mapping = $runtime->getFetchMapping();
		$prevRoot = new RootLoadBranch($query);
		$prevOwner = $prevRoot->seed(['id' => 1]);
		$prevBranch = new RelationLoadBranch($query->posts, $prevRoot, $query->posts->getLoader(), $mapping);
		$prevTarget = $prevBranch->put(['id' => 10, 'userId' => 1, 'title' => 'Hello']);
		$currRoot = new RootLoadBranch($query);
		$currOwner = $currRoot->seed(['id' => 1]);
		$currBranch = new RelationLoadBranch($query->posts, $currRoot, $query->posts->getLoader(), $mapping);
		$currTarget = $currBranch->put(['id' => 10, 'userId' => 1, 'title' => 'Hello']);
		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage($reason);
		match ($handle) {
			'owner' => $currBranch->correlate($currTarget, [$prevOwner]),
			'target' => $currBranch->correlate($prevTarget, [$currOwner]),
		};
	}

	public function testCustomSqlLoaderCanAllocateColumnWithoutTouchingFetchMapping(): void
	{
		$users = new SelectQuery($this->makeBasicRegistry(AllocatedColumnPostsLoader::class)->getCollection('users'), new AllocatedColumnExecutor());
		$users->posts->select('title')->separate();

		self::assertSame([[
			'id' => 1,
			'name' => 'Ada',
			'posts' => [['title' => 'Hello']],
		]], $users->fetchAll());
		self::assertSame(['tagged'], LifecycleEvents::$events);
	}

	public function testDefaultJoinedDescendantUnderQueryLessBranchFallsBackToSeparateQuery(): void
	{
		$users = new SelectQuery(
			$this->makeDynamicDescendantRegistry(DynamicDeferredPostsLoader::class)->getCollection('users'),
			new DynamicDescendantExecutor(),
		);
		$users->posts->select('title');
		$users->posts->author->select('name');

		self::assertSame([
			[
				'id' => 1,
				'name' => 'Ada',
				'posts' => [[
					'title' => 'Dynamic Hello',
					'author' => ['name' => 'Ana'],
				]],
			],
			[
				'id' => 2,
				'name' => 'Grace',
				'posts' => [],
			],
		], $users->fetchAll());
	}

	public function testExplicitJoinOverrideUnderQueryLessBranchIsRejected(): void
	{
		$executor = $this->createMock(QueryExecutorInterface::class);
		$executor->expects(self::never())->method('fetchAll');

		$users = new SelectQuery(
			$this->makeDynamicDescendantRegistry(DynamicDeferredPostsLoader::class)->getCollection('users'),
			$executor,
		);
		$users->posts->select('title');
		$users->posts->author->select('name')->join();

		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('cannot use JOIN loading because its parent branch has no query context');

		$users->fetchAll();
	}

	public function testCustomJoinOnlyLoaderUnderQueryLessBranchThrowsRelationLoaderException(): void
	{
		$executor = $this->createMock(QueryExecutorInterface::class);
		$executor->expects(self::never())->method('fetchAll');

		$users = new SelectQuery(
			$this->makeDynamicDescendantRegistry(DynamicDeferredPostsLoader::class, NestedAuthorLoader::class)->getCollection('users'),
			$executor,
		);
		$users->posts->select('title');
		$users->posts->author->select('name');

		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('cannot use JOIN loading because its parent branch has no query context');

		$users->fetchAll();
	}

	public function testAliasedCompositeKeysDeduplicateRootsAndAttachChildren(): void
	{
		$users = new SelectQuery($this->makeCompositeDedupRegistry()->getCollection('employees'), new CompositeDedupExecutor());
		$users->badges->select('label');
		$users->select($users->tenantId->as('tenant'), $users->name->as('employee'));

		self::assertSame([
			['tenant' => 1, 'employee' => 'Ada', 'badges' => [['label' => 'Core']]],
			['tenant' => 1, 'employee' => 'Grace', 'badges' => [['label' => 'Core']]],
			['tenant' => 2, 'employee' => 'Ada', 'badges' => [['label' => 'Ops']]],
		], $users->fetchAll());
	}

	public function testRootPrimaryKeyColumnsAreAllocatedInFetchMappingWhenOmittedFromPublicSelect(): void
	{
		$executor = new LifecycleExecutor();
		$users = new SelectQuery($this->makeBasicRegistry(LifecycleRecordingLoader::class)->getCollection('users'), $executor);
		$users->select($users->name);
		$users->posts->separate();
		$runtime = new LoadRuntime($users, $executor, $users->getRepresentationSchema());
		$rows = $runtime->fetchAll();

		$selectedFields = array_map(
			static fn ($expression): string => $expression->getSelectionKey(),
			$runtime->getFetchMapping()->getExpressionsForQuery($users),
		);

		self::assertSame([['name' => 'Ada', 'posts' => []]], $rows);
		self::assertContains('id', $selectedFields);
	}

	public function testReadOnlyLoadRuntimeSkipsImplicitFlatIdentityColumns(): void
	{
		$executor = new NestedLifecycleExecutor();
		$users = new SelectQuery($this->makeNestedRegistry()->getCollection('users'), $executor);
		$users->select($users->id, $users->name);
		$users->posts->select($users->posts->title, $users->posts->author->name->as('authorName'))->separate();

		$runtime = new LoadRuntime($users, $executor, $users->getRepresentationSchema());
		$rows = iterator_to_array($runtime->fetchRows(false));

		self::assertSame([[
			'id' => 1,
			'name' => 'Ada',
			'posts' => [[
				'title' => 'Hello',
				'authorName' => 'Ana',
			]],
		]], $rows);

		$postExpressions = $runtime->getFetchMapping()->getExpressionsForQuery(LifecycleEvents::$querySnapshots['posts']);
		$selectedFields = array_map(
			static fn ($expression): string => $expression->getSelectionKey(),
			$postExpressions,
		);
		self::assertContains('title', $selectedFields);
		self::assertNotContains('author.id', $selectedFields);
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testConstrainedChildCannotSupplyAFlatFieldForAParentWithoutASqlSource(bool $paginate): void
	{
		$query = new SelectQuery($this->makeDynamicDescendantRegistry(FilePosts::class)->getCollection('users'), new DynamicDescendantExecutor());
		$query->posts->select($query->posts->author->name->as('authorName'));
		$author = $query->posts->author->select('id');
		if ($paginate) {
			$author->offset(1);
		} else {
			$author->where($author->id->eq(999));
		}

		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage("Flat field 'authorName'");
		$query->fetchAll();
	}

	public function testFileEnrichmentFinishesBeforeTheSqlChildAndResetsEachRead(): void
	{
		$query = new SelectQuery($this->makeDynamicDescendantRegistry(FilePosts::class)->getCollection('users'), new DynamicDescendantExecutor());
		$query->posts->select('title')->author->select('name');
		foreach ([1, 2] as $_) {
			$rows = $query->fetchAll();
			self::assertSame([['title' => 'From disk', 'author' => ['name' => 'Ana']]], $rows[0]['posts']);
			self::assertSame([], $rows[1]['posts']);
			self::assertLoadClosed(LifecycleEvents::$branches['posts']);
		}
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testFileEnrichmentOnlyReadsPostsForTheCurrentOwners(): void
	{
		$registry = $this->makeDynamicDescendantRegistry(FilePosts::class);
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql("INSERT INTO users VALUES (1, 'Ada'), (2, 'Grace')");
		$query = new SelectQuery($registry->getCollection('users'), new SelectExecutor($db));
		$query->select('id')->posts->select('title')->author->select('name');

		// No author query can run until a post matches.
		self::assertSame(['id' => 2, 'posts' => []], $query->fetchOne(2));
		self::assertNull($query->fetchOne(3));
		$db->sql('CREATE TABLE authors (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql("INSERT INTO authors VALUES (7, 'Ana')");
		self::assertSame([['title' => 'From disk', 'author' => ['name' => 'Ana']]], $query->fetchOne(1)['posts']);
		self::assertSame([], $query->fetchOne(2)['posts']);
	}

	public function testNearestInputReplaysDuplicateKeysAcrossThreeLevelsAndIsolatesAliases(): void
	{
		$defs = new Definitions();
		$users = $defs->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->hasMany('peers', 'users')->innerKey('id')->outerKey('id')->metadata('query.loader', SharedInput::class);
		$query = new SelectQuery($defs->build()->getCollection('users'), new LifecycleExecutor());
		$first = $query->relation('peers', 'first')->select('name');
		$first->peers->select('name')->peers->select('name')->peers->select('name');
		$first->relation('peers', 'closer')->select('name')->peers->select('name');
		$first->relation('peers', 'empty')->select('name')->peers->select('name');
		$first->relation('peers', 'explicitEmpty')->select('name')->peers->select('name');
		$first->relation('peers', 'returned')->select('name')->peers->select('name');
		$query->relation('peers', 'second')->select('name');
		$query->fetchAll();
		$seen = LifecycleEvents::$referenceSnapshots;
		self::assertSame([1, 2], $seen['first.peers.peers.peers']);
		self::assertSame([3], $seen['first.closer.peers']);
		self::assertSame([], $seen['first.empty.peers']);
		self::assertSame([], $seen['first.explicitEmpty.peers']);
		self::assertSame([5, 6], $seen['first.returned']);
		self::assertSame([5, 6], $seen['first.returned.peers']);
		self::assertSame([4], $seen['second']);
		self::assertLoadClosed(LifecycleEvents::$branches['first']);
		self::assertNull(SharedInput::$token->get());
	}

	public function testInheritedRowsTransformPerBatchAndIndependentReadsRunOnceForAllBatches(): void
	{
		$defs = new Definitions();
		$users = $defs->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->hasMany('peers', 'users')->innerKey('id')->outerKey('id')->metadata('query.loader', SharedInput::class);
		$query = new SelectQuery($defs->build()->getCollection('users'), new LifecycleExecutor());
		$chunks = $query->relation('peers', 'chunks')->select('id');
		$chunks->relation('peers', 'transform')->select('id')->peers->select('id');
		$chunks->relation('peers', 'copy')->select('id');
		$chunks->relation('peers', 'once')->select('id');
		$query->fetchAll();

		self::assertSame([201], LifecycleEvents::$referenceSnapshots['chunks.once']);
		self::assertSame(range(1, 201), LifecycleEvents::$referenceSnapshots['chunks.copy']);
		self::assertSame(range(2, 202), LifecycleEvents::$referenceSnapshots['chunks.transform.peers']);
		self::assertNull(SharedInput::$token->get());
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testLoadByKeyUsesSuppliedExecutorAndPreservesAliasedSelection(bool $bound): void
	{
		$users = $this->makeBasicRegistry(HasManyLoader::class)->getCollection('users');
		$query = new SelectQuery($users, $bound ? new SelectExecutor(Database::sqliteMemory()) : null);
		$posts = $query->relation('posts', 'recent');
		$posts->select('id')->separate();
		$posts->where($posts->id->gt(10));
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, userId INTEGER, title TEXT)');
		$db->sql("INSERT INTO posts VALUES (10, 1, 'old'), (11, 1, 'recent'), (12, 2, 'other')");
		$result = LoadRuntime::loadByKey($posts, [1], new SelectExecutor($db));
		$binding = $result['binding'];
		self::assertTrue($binding->isMany());
		self::assertCount(1, $binding->getMembers());
		self::assertSame(11, $binding->getMembers()[0]->get('id'));
		self::assertNotEmpty($binding->getSteps());
		self::assertSame($bound, $query->isExecutable());
	}

	public function testSeparateRowsRequireIdentityEvenWhenAllKeyFieldsAreNull(): void
	{
		$users = $this->makeBasicRegistry(HasManyLoader::class)->getCollection('users');
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE posts (id INTEGER, userId INTEGER, title TEXT)');
		$db->sql("INSERT INTO posts VALUES (NULL, 1, 'missing')");
		$query = new SelectQuery($users);
		$query->posts->select('title')->separate();

		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('Incomplete identity for posts');
		LoadRuntime::loadByKey($query->posts, [1], new SelectExecutor($db));
	}

	#[TestWith(['lateBatches', 'Supply batches during fetch()'])]
	#[TestWith(['unfinished', 'Unfinished input for unfinished'])]
	#[TestWith(['forgotten', 'Unfinished input for forgotten'])]
	#[TestWith(['ambiguous', 'supplied and returned rows for ambiguous'])]
	#[TestWith(['invalid', 'Invalid fetch result for invalid'])]
	#[TestWith(['stalled', 'Stalled fetch'])]
	#[TestWith(['throwing', 'generator'])]
	#[TestWith(['partial', 'title'])]
	public function testFailedProducerDiscardsExecutionState(string $name, string $reason): void
	{
		$query = new SelectQuery($this->makeBasicRegistry(SharedInput::class)->getCollection('users'), new LifecycleExecutor());
		$query->relation('posts', $name)->select('title');

		try {
			$query->fetchAll();
			self::fail('Invalid producer completed.');
		} catch (LoadRuntimeException|RelationLoaderException|RuntimeException $error) {
			self::assertStringContainsString($reason, $error->getMessage());
		}
		self::assertLoadClosed(LifecycleEvents::$branches[$name]);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testLoadByKeyReturnsDestinationRecordsForM2MAndRollsBackOnFailure(): void
	{
		$defs = new Definitions();
		$posts = $defs->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('title', 'string');
		$posts->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('post_tags')->innerKey('postId')->outerKey('tagId');
		$postTags = $defs->collection('post_tags')->primaryKey('id');
		$postTags->field('id', 'int');
		$postTags->field('postId', 'int');
		$postTags->field('tagId', 'int');
		$tags = $defs->collection('tags')->primaryKey('id');
		$tags->field('id', 'int');
		$tags->field('name', 'string');
		$registry = $defs->build();

		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT)');
		$db->sql('CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql('CREATE TABLE post_tags (id INTEGER PRIMARY KEY, postId INTEGER, tagId INTEGER)');
		$db->sql("INSERT INTO posts VALUES (1, 'First')");
		$db->sql("INSERT INTO tags VALUES (10, 'PHP'), (20, 'SQL')");
		$db->sql('INSERT INTO post_tags VALUES (100, 1, 10), (101, 1, 20)');

		$query = new SelectQuery($registry->getCollection('posts'));
		$query->tags->select('name');
		$result = LoadRuntime::loadByKey($query->tags, [1], new SelectExecutor($db));
		$binding = $result['binding'];

		self::assertTrue($binding->isMany());
		self::assertSame(RelationCoverage::Full, $binding->getCoverage());
		self::assertSame(['tags', 'tags'], array_map(static fn (Record $record): string => $record->collection->getName(), $binding->getMembers()));
		self::assertSame([10, 20], array_map(static fn (Record $record): int => $record->get('id'), $binding->getMembers()));
		self::assertNotEmpty($binding->getSteps());

		// Atomic rollback when step 0 ingests a pivot record and step 1 throws.
		$failingDefs = new Definitions();
		$fPosts = $failingDefs->collection('posts')->primaryKey('id');
		$fPosts->field('id', 'int');
		$fPosts->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('post_tags')->innerKey('postId')->outerKey('tagId')->end()
			->metadata('query.loader', AtomicPivotStepZeroLoader::class);
		$fPivot = $failingDefs->collection('post_tags')->primaryKey('id');
		$fPivot->field('id', 'int');
		$fPivot->field('postId', 'int');
		$fPivot->field('tagId', 'int');
		$fPivot->belongsTo('tag', 'tags')->innerKey('tagId')->outerKey('id')
			->metadata('query.loader', AtomicFailingStepOneLoader::class);
		$fTags = $failingDefs->collection('tags')->primaryKey('id');
		$fTags->field('id', 'int');
		$fTags->field('name', 'string');
		$failingRegistry = $failingDefs->build();

		$session = new Session($db, $failingRegistry);

		try {
			$session->loadRelation($failingRegistry->getCollection('posts')->getRelation('tags'), [1]);
			self::fail('Expected step 1 failure.');
		} catch (RuntimeException $error) {
			self::assertSame('step 1 failed', $error->getMessage());
		}

		self::assertSame([], $session->recordStore->query($failingRegistry->getCollection('post_tags'))->getAll());
		self::assertSame([], $session->recordStore->query($failingRegistry->getCollection('tags'))->getAll());
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testRetainedMultiStepLoadHandlesAreClosedAndNonCloneable(bool $failStepOne): void
	{
		$defs = new Definitions();
		$posts = $defs->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('post_tags')->innerKey('postId')->outerKey('tagId')->end()
			->metadata('query.loader', MultiStepRetainStepZeroLoader::class);
		$pivot = $defs->collection('post_tags')->primaryKey('id');
		$pivot->field('id', 'int');
		$pivot->field('postId', 'int');
		$pivot->field('tagId', 'int');
		$pivot->belongsTo('tag', 'tags')->innerKey('tagId')->outerKey('id')
			->metadata('query.loader', $failStepOne ? AtomicFailingStepOneLoader::class : MultiStepRetainStepOneLoader::class);
		$tags = $defs->collection('tags')->primaryKey('id');
		$tags->field('id', 'int');
		$tags->field('name', 'string');
		$registry = $defs->build();

		$executor = new class () implements QueryExecutorInterface {
			public function fetchAll(SelectQuery $query): array
			{
				return [StubQueryRowProjector::project($query, ['id' => 1])];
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
		$query->tags->select('name');

		try {
			$query->fetchAll();
			self::assertFalse($failStepOne, 'Expected step 1 failure.');
		} catch (RuntimeException $error) {
			self::assertTrue($failStepOne);
			self::assertSame('step 1 failed', $error->getMessage());
		}

		self::assertCount(2, LifecycleEvents::$retainedLoads);
		foreach (LifecycleEvents::$retainedLoads as $load) {
			self::assertLoadClosed($load);
		}
	}

	public function testGetReferencesHandlesNullableCompositeCustomAndEmptyFields(): void
	{
		$defs = new Definitions();
		$owners = $defs->collection('owners')->primaryKey('id');
		$owners->field('id', 'int');
		$owners->field('code', 'int')->nullable(true);
		$owners->field('tenant', 'int')->nullable(true);
		$owners->field('slug', 'string')->nullable(true);
		$owners->field('meta', 'json')->nullable(true);
		$owners->relation('custom', SharedPostsRelation::class)->collection('items')
			->metadata('query.loader', ReferencesProbeLoader::class);
		$items = $defs->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$registry = $defs->build();

		$executor = new class () implements QueryExecutorInterface {
			public function fetchAll(SelectQuery $query): array
			{
				return StubQueryRowProjector::projectAll($query, [
					['id' => 1, 'code' => 10, 'tenant' => 1, 'slug' => 'a', 'meta' => '["nested"]'],
					['id' => 2, 'code' => null, 'tenant' => 1, 'slug' => null, 'meta' => null],
					['id' => 3, 'code' => 10, 'tenant' => 2, 'slug' => 'b', 'meta' => null],
					['id' => 4, 'code' => 20, 'tenant' => 1, 'slug' => 'a', 'meta' => null],
				]);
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

		$query = new SelectQuery($registry->getCollection('owners'), $executor);
		$query->select('id', 'code', 'tenant', 'slug', 'meta');
		$query->custom->select('id');
		$query->fetchAll();

		self::assertSame([], LifecycleEvents::$referenceSnapshots['empty']);
		self::assertSame([10, 20], LifecycleEvents::$referenceSnapshots['single']);
		self::assertSame([
			['tenant' => 1, 'slug' => 'a'],
			['tenant' => 2, 'slug' => 'b'],
		], LifecycleEvents::$referenceSnapshots['composite']);
		self::assertInstanceOf(LoadRuntimeException::class, LifecycleEvents::$referenceSnapshots['missing']);
		self::assertSame(['["nested"]'], LifecycleEvents::$referenceSnapshots['json']);
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testExecutionHandlesAndScratchValuesReleaseWithoutCyclicGc(bool $fail): void
	{
		$wasEnabled = gc_enabled();
		gc_disable();

		try {
			$run = function () use ($fail): array {
				$defs = new Definitions();
				$posts = $defs->collection('posts')->primaryKey('id');
				$posts->field('id', 'int');
				$posts->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
					->through('post_tags')->innerKey('postId')->outerKey('tagId')->end()
					->metadata('query.loader', GcProbeStepZeroLoader::class);
				$pivot = $defs->collection('post_tags')->primaryKey('id');
				$pivot->field('id', 'int');
				$pivot->field('postId', 'int');
				$pivot->field('tagId', 'int');
				$pivot->belongsTo('tag', 'tags')->innerKey('tagId')->outerKey('id')
					->metadata('query.loader', $fail ? AtomicFailingStepOneLoader::class : MultiStepRetainStepOneLoader::class);
				$tags = $defs->collection('tags')->primaryKey('id');
				$tags->field('id', 'int');
				$tags->field('name', 'string');
				$registry = $defs->build();
				$executor = new class () implements QueryExecutorInterface {
					public function fetchAll(SelectQuery $query): array
					{
						return [StubQueryRowProjector::project($query, ['id' => 1])];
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
				$query->tags->select('name');
				$retained = null;

				try {
					$query->fetchAll();
				} catch (RuntimeException) {
					$retained = LifecycleEvents::$retainedLoads[0] ?? null;
				}

				$refs = [
					'saved' => LifecycleEvents::$retainedSaved,
					'batch' => LifecycleEvents::$retainedBatch,
					'record' => LifecycleEvents::$retainedRecord,
					'load' => WeakReference::create(LifecycleEvents::$retainedLoads[0]),
					'stepOneLoad' => WeakReference::create(LifecycleEvents::$retainedLoads[1]),
				];
				LifecycleEvents::$retainedLoads = [];
				if (! $fail) {
					$retained = null;
				}

				return [$refs, $retained];
			};

			[$refs, $retained] = $run();
			self::assertNull($refs['saved']->get(), 'Saved scratch value must release without gc_collect_cycles().');
			self::assertNull($refs['batch']->get(), 'Batch row value must release without gc_collect_cycles().');
			self::assertNull($refs['record']->get(), 'Detached record must release without gc_collect_cycles().');
			self::assertNull($refs['stepOneLoad']->get(), 'Step 1 Load handle must release without gc_collect_cycles().');
			if (! $fail) {
				self::assertNull($refs['load']->get(), 'Unretained step 0 Load handle must release without gc_collect_cycles().');
			} else {
				self::assertInstanceOf(Load::class, $retained);
				self::assertLoadClosed($retained);
			}
		} finally {
			if ($wasEnabled) {
				gc_enable();
			}
		}
	}

	private static function assertLoadClosed(Load $load): void
	{
		try {
			$_ = clone $load;
			self::fail('Expected cloning a Load handle to throw LogicException.');
		} catch (LogicException) {
		}

		foreach ([
			static fn () => $load->put(['id' => 1]),
			static fn () => $load->save('k', 'v'),
			static fn () => $load->has('k'),
			static fn () => $load->get('k'),
			static fn () => $load->getOwners(),
			static fn () => $load->getReferences(),
		] as $call) {
			try {
				$call();
				self::fail('Expected closed Load handle to throw LoadRuntimeException.');
			} catch (LoadRuntimeException $error) {
				self::assertStringContainsString('closed', $error->getMessage());
			}
		}
	}

	public function testMissingInputIdentifiesLevel(): void
	{
		$query = new SelectQuery($this->makeBasicRegistry(SharedInput::class)->getCollection('users'));
		$root = new RootLoadBranch($query);
		$this->expectException(LoadRuntimeException::class);
		$this->expectExceptionMessage('users');
		$root->getRows();
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testKeylessThroughLevelPreservesDirectPutAndJoinedPutRow(): void
	{
		$defs = new Definitions();
		$posts = $defs->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('title', 'string');
		$posts->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('post_tags')->innerKey('postId')->outerKey('tagId');
		$posts->manyToMany('customTags', 'tags')->innerKey('id')->outerKey('id')
			->through('post_tags')->innerKey('postId')->outerKey('tagId')->end()
			->metadata('query.loader', KeylessThroughLoader::class);

		$postTags = $defs->collection('post_tags');
		$postTags->field('postId', 'int');
		$postTags->field('tagId', 'int');

		$tags = $defs->collection('tags')->primaryKey('id');
		$tags->field('id', 'int');
		$tags->field('name', 'string');

		$registry = $defs->build();
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT)');
		$db->sql('CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql('CREATE TABLE post_tags (postId INTEGER, tagId INTEGER)');
		$db->sql("INSERT INTO posts VALUES (1, 'First'), (2, 'Empty')");
		$db->sql("INSERT INTO tags VALUES (10, 'PHP'), (20, 'SQL')");
		$db->sql('INSERT INTO post_tags VALUES (1, 10), (1, 10), (1, 20)');

		$query = new SelectQuery($registry->getCollection('posts'), new SelectExecutor($db));
		$query->select('id', 'title');
		$query->tags->select('name');
		$query->customTags->select('name');

		self::assertSame([
			[
				'id' => 1,
				'title' => 'First',
				'tags' => [['name' => 'PHP'], ['name' => 'SQL']],
				'customTags' => [['name' => 'PHP'], ['name' => 'SQL']],
			],
			[
				'id' => 2,
				'title' => 'Empty',
				'tags' => [],
				'customTags' => [],
			],
		], $query->fetchAll());
	}

	private function makeBasicRegistry(string $loader): Registry
	{
		$definitions = new Definitions();

		$users = $definitions->collection('users');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->primaryKey('id');
		$users->hasMany('posts', 'posts')
			->innerKey('id')
			->outerKey('userId')
			->metadata('query.loader', $loader)
			->end();

		$posts = $definitions->collection('posts');
		$posts->field('id', 'int');
		$posts->field('userId', 'int');
		$posts->field('title', 'string');
		$posts->primaryKey('id');
		$registry = $definitions->build();

		return $registry;
	}

	private function makeNestedRegistry(): Registry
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
		$posts->belongsTo('author', 'authors')->innerKey('authorId')->outerKey('id')->metadata('query.loader', NestedAuthorLoader::class)->end();

		$users = $definitions->collection('users');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->primaryKey('id');
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('userId')->metadata('query.loader', NestedPostsLoader::class)->end();
		$registry = $definitions->build();

		return $registry;
	}

	private function makeRootRequirementRegistry(): Registry
	{
		$definitions = new Definitions();

		$users = $definitions->collection('users');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->primaryKey('id');
		$users->hasMany('posts', 'posts')->innerKey('name')->outerKey('title')->metadata('query.loader', RootFieldRequirementLoader::class)->end();

		$posts = $definitions->collection('posts');
		$posts->field('id', 'int');
		$posts->field('userId', 'int');
		$posts->field('title', 'string');
		$posts->primaryKey('id');
		$registry = $definitions->build();

		return $registry;
	}

	private function makeHiddenRootRequirementRegistry(): Registry
	{
		$definitions = new Definitions();

		$users = $definitions->collection('users');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->field('secret', 'string')->hidden(true)->end();
		$users->primaryKey('id');
		$users->hasMany('posts', 'posts')->innerKey('secret')->outerKey('title')->metadata('query.loader', HiddenRootFieldRequirementLoader::class)->end();

		$posts = $definitions->collection('posts');
		$posts->field('id', 'int');
		$posts->field('title', 'string');
		$posts->primaryKey('id');
		$registry = $definitions->build();

		return $registry;
	}

	private function makeMixedAttachmentRegistry(): Registry
	{
		$definitions = new Definitions();

		$profiles = $definitions->collection('profiles');
		$profiles->field('id', 'int');
		$profiles->field('userId', 'int');
		$profiles->field('bio', 'string');
		$profiles->primaryKey('id');

		$posts = $definitions->collection('posts');
		$posts->field('id', 'int');
		$posts->field('userId', 'int');
		$posts->field('title', 'string');
		$posts->primaryKey('id');

		$users = $definitions->collection('users');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->field('userId', 'int');
		$users->primaryKey('id');
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('userId')->metadata('query.loader', JoinedProfileLoader::class)->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('userId')->metadata('query.loader', ExecutingLifecycleLoader::class)->end();
		$registry = $definitions->build();

		return $registry;
	}

	private function makeNestedAttachmentRegistry(): Registry
	{
		$definitions = new Definitions();

		$authors = $definitions->collection('authors');
		$authors->field('id', 'int');
		$authors->field('name', 'string');
		$authors->primaryKey('id');

		$comments = $definitions->collection('comments');
		$comments->field('id', 'int');
		$comments->field('postId', 'int');
		$comments->field('body', 'string');
		$comments->primaryKey('id');

		$posts = $definitions->collection('posts');
		$posts->field('id', 'int');
		$posts->field('userId', 'int');
		$posts->field('authorId', 'int');
		$posts->field('title', 'string');
		$posts->field('postId', 'int');
		$posts->primaryKey('id');
		$posts->belongsTo('author', 'authors')->innerKey('authorId')->outerKey('id')->metadata('query.loader', NestedAuthorLoader::class)->end();
		$posts->hasMany('comments', 'comments')->innerKey('id')->outerKey('postId')->metadata('query.loader', NestedCommentsLoader::class)->end();

		$users = $definitions->collection('users');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->primaryKey('id');
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('userId')->metadata('query.loader', SeparateNestedPostsLoader::class)->end();
		$registry = $definitions->build();

		return $registry;
	}

	private function makeMultiPassBoundaryRegistry(): Registry
	{
		$definitions = new Definitions();

		$comments = $definitions->collection('comments');
		$comments->field('id', 'int');
		$comments->field('postId', 'int');
		$comments->field('body', 'string');
		$comments->primaryKey('id');

		$posts = $definitions->collection('posts');
		$posts->field('id', 'int');
		$posts->field('userId', 'int');
		$posts->field('title', 'string');
		$posts->primaryKey('id');
		$posts->hasMany('comments', 'comments')->innerKey('id')->outerKey('postId')->metadata('query.loader', BoundaryChildLoader::class)->end();

		$users = $definitions->collection('users');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->primaryKey('id');
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('userId')->metadata('query.loader', BoundaryParentLoader::class)->end();
		$registry = $definitions->build();

		return $registry;
	}

	private function makeCompositeDedupRegistry(): Registry
	{
		$definitions = new Definitions();

		$badges = $definitions->collection('employee_badges');
		$badges->field('tenantId', 'int');
		$badges->field('employeeName', 'string');
		$badges->field('label', 'string');
		$badges->primaryKey('tenantId', 'employeeName');

		$employees = $definitions->collection('employees');
		$employees->field('tenantId', 'int');
		$employees->field('accountId', 'int');
		$employees->field('name', 'string');
		$employees->hasMany('badges', 'employee_badges')
			->innerKey(['tenantId', 'name'])
			->outerKey(['tenantId', 'employeeName'])
			->end();
		$employees->primaryKey('tenantId', 'name');
		$registry = $definitions->build();

		return $registry;
	}

	private function makeDynamicDescendantRegistry(
		string $postsLoader,
		string $authorLoader = BelongsToLoader::class,
	): Registry {
		$definitions = new Definitions();

		$authors = $definitions->collection('authors');
		$authors->field('id', 'int');
		$authors->field('name', 'string');
		$authors->primaryKey('id');

		$comments = $definitions->collection('comments');
		$comments->field('id', 'int');
		$comments->field('postId', 'int');
		$comments->field('body', 'string');
		$comments->primaryKey('id');

		$posts = $definitions->collection('posts');
		$posts->field('id', 'int');
		$posts->field('userId', 'int');
		$posts->field('authorId', 'int');
		$posts->field('title', 'string');
		if ($postsLoader === PublishedPosts::class) {
			$posts->field('published', 'bool');
		}
		$posts->primaryKey('id');
		$posts->belongsTo('author', 'authors')->innerKey('authorId')->outerKey('id')->metadata('query.loader', $authorLoader)->end();
		$posts->hasMany('comments', 'comments')->innerKey('id')->outerKey('postId')->metadata('query.loader', HasManyLoader::class)->end();

		$users = $definitions->collection('users');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->primaryKey('id');
		if ($postsLoader === DirectAttachDynamicPostsLoader::class) {
			$users->relation('posts', SharedPostsRelation::class)->collection('posts')->metadata('query.loader', $postsLoader);
		} else {
			$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('userId')->metadata('query.loader', $postsLoader)->end();
		}
		$registry = $definitions->build();

		return $registry;
	}
}

final class LifecycleEvents
{
	/** @var array<string, Load> */
	public static array $branches = [];

	/** @var list<string> */
	public static array $events = [];

	/** @var array<array-key, mixed> */
	public static array $referenceSnapshots = [];

	/** @var array<string, bool> */
	public static array $attachmentModes = [];

	/** @var list<string> */
	public static array $plannedRootColumns = [];

	/** @var array<string, array<string, string>> */
	public static array $columnSnapshots = [];

	/** @var array<string, list<string>> */
	public static array $requiredSnapshots = [];

	/** @var array<string, SelectQuery> */
	public static array $querySnapshots = [];

	/** @var array<string, list<Record>> */
	public static array $ownerSnapshots = [];

	/** @var array<string, mixed>|null */
	public static ?array $extractSnapshot = null;

	public static ?Closure $crossFetchHook = null;

	public static ?string $crossFetchError = null;

	public static ?WeakReference $retainedSaved = null;

	public static ?WeakReference $retainedBatch = null;

	public static ?WeakReference $retainedRecord = null;

	/** @var list<Load> */
	public static array $retainedLoads = [];
}

final class LifecycleExecutor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		return match ($query->getCollection()->getName()) {
			'users' => [StubQueryRowProjector::project($query, ['id' => 1, 'name' => 'Ada'])],
			'posts' => [StubQueryRowProjector::project($query, ['id' => 10, 'userId' => 1, 'title' => 'Hello'])],
			default => [],
		};
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		return null;
	}

	public function iterate(SelectQuery $query): iterable
	{
		return [];
	}
}

final class ExplicitRootSelectionExecutor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		return match ($query->getCollection()->getName()) {
			'users' => [StubQueryRowProjector::project($query, ['name' => 'Ada', 'id' => 1])],
			'posts' => [StubQueryRowProjector::project($query, ['id' => 10, 'userId' => 1, 'title' => 'Hello'])],
			default => [],
		};
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		return null;
	}

	public function iterate(SelectQuery $query): iterable
	{
		return [];
	}
}

final class AliasedRootSelectionExecutor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		return match ($query->getCollection()->getName()) {
			'users' => [StubQueryRowProjector::project($query, ['name' => 'Ada', 'id' => 1])],
			'posts' => [StubQueryRowProjector::project($query, ['id' => 10, 'userId' => 1, 'title' => 'Hello'])],
			default => [],
		};
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		return null;
	}

	public function iterate(SelectQuery $query): iterable
	{
		return [];
	}
}

final class AliasOnlyRootExecutor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		return [StubQueryRowProjector::project($query, ['name' => 'Ada', 'id' => 1])];
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		return null;
	}

	public function iterate(SelectQuery $query): iterable
	{
		return [];
	}
}

final class HiddenRootRequirementExecutor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		return match ($query->getCollection()->getName()) {
			'users' => [StubQueryRowProjector::project($query, ['id' => 1, 'name' => 'Ada', 'secret' => 'shh'])],
			'posts' => [],
			default => [],
		};
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		return null;
	}

	public function iterate(SelectQuery $query): iterable
	{
		return [];
	}
}

final class NestedLifecycleExecutor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		return match ($query->getCollection()->getName()) {
			'users' => [StubQueryRowProjector::project($query, ['id' => 1, 'name' => 'Ada'])],
			'posts' => [StubQueryRowProjector::project($query, [
				'id' => 10,
				'userId' => 1,
				'authorId' => 7,
				'title' => 'Hello',
				'author.id' => 7,
				'author.name' => 'Ana',
			])],
			default => [],
		};
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		return null;
	}

	public function iterate(SelectQuery $query): iterable
	{
		return [];
	}
}

final class MixedAttachmentExecutor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		return match ($query->getCollection()->getName()) {
			'users' => [StubQueryRowProjector::project($query, [
				'name' => 'Ada',
				'id' => 1,
				'userId' => 1,
				'profile.id' => 50,
				'profile.userId' => 1,
				'profile.bio' => 'Bio',
			])],
			'posts' => [StubQueryRowProjector::project($query, ['id' => 10, 'userId' => 1, 'title' => 'Hello'])],
			default => [],
		};
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		return null;
	}

	public function iterate(SelectQuery $query): iterable
	{
		return [];
	}
}

final class NestedAttachmentExecutor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		return match ($query->getCollection()->getName()) {
			'users' => [StubQueryRowProjector::project($query, ['id' => 1, 'name' => 'Ada'])],
			'posts' => [StubQueryRowProjector::project($query, [
				'id' => 10,
				'userId' => 1,
				'authorId' => 7,
				'title' => 'Hello',
				'postId' => 10,
				'author.id' => 7,
				'author.name' => 'Ana',
			])],
			'comments' => [StubQueryRowProjector::project($query, ['id' => 100, 'postId' => 10, 'body' => 'Hi'])],
			default => [],
		};
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		return null;
	}

	public function iterate(SelectQuery $query): iterable
	{
		return [];
	}
}

final class MultiPassBoundaryExecutor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		return match ($query->getCollection()->getName()) {
			'users' => [StubQueryRowProjector::project($query, ['id' => 1, 'name' => 'Ada'])],
			'posts' => [StubQueryRowProjector::project($query, ['id' => 10, 'userId' => 1, 'title' => 'Hello'])],
			'comments' => [StubQueryRowProjector::project($query, ['id' => 100, 'postId' => 10, 'body' => 'Hi'])],
			default => [],
		};
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		return null;
	}

	public function iterate(SelectQuery $query): iterable
	{
		return [];
	}
}

final class CompositeDedupExecutor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		$rows = match ($query->getCollection()->getName()) {
			'employees' => [
				['tenantId' => 1, 'accountId' => 10, 'name' => 'Ada'],
				['tenantId' => 1, 'accountId' => 10, 'name' => 'Ada'],
				['tenantId' => 1, 'accountId' => 10, 'name' => 'Grace'],
				['tenantId' => 2, 'accountId' => 20, 'name' => 'Ada'],
			],
			'employee_badges' => [
				['tenantId' => 1, 'employeeName' => 'Ada', 'label' => 'Core'],
				['tenantId' => 1, 'employeeName' => 'Ada', 'label' => 'Core'],
				['tenantId' => 1, 'employeeName' => 'Grace', 'label' => 'Core'],
				['tenantId' => 2, 'employeeName' => 'Ada', 'label' => 'Ops'],
			],
			default => [],
		};

		return StubQueryRowProjector::projectAll($query, $rows);
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		return null;
	}

	public function iterate(SelectQuery $query): iterable
	{
		return [];
	}
}

abstract class LifecycleTestLoader extends AbstractLoader
{
	protected function prepareSeparateQuery(Load $branch): void
	{
		$relation = $branch->getSelection();
		$definition = $relation->getDefinition();
		LifecycleEvents::$branches[$relation->getName()] = $branch;
		$query = new SelectQuery($relation->getCollection(), new LifecycleExecutor());
		$branch->bindSource($query);
		LifecycleEvents::$attachmentModes[$relation->getName()] = $branch->getQuery() === $relation->getQuery();
		$branch->requireFields($relation->getCollection()->getPrimaryKey());
		$branch->requireFields($definition->getOuterKeys());
		$branch->requireOwnerFields($definition->getInnerKeys());
	}
}

final class LifecycleRecordingLoader extends LifecycleTestLoader
{
	public function fetch(Load $branch): ?Closure
	{
		$relation = $branch->getSelection();
		LifecycleEvents::$events[] = 'load:' . $relation->getName();
		$this->prepareSeparateQuery($branch);

		return $this->loadData(...);
	}

	public function loadData(Load $branch): void
	{
		$relation = $branch->getSelection();
		LifecycleEvents::$events[] = 'loadData:' . $relation->getName();
		LifecycleEvents::$requiredSnapshots[$relation->getName()] = $branch->getRequiredFieldNames();
		LifecycleEvents::$ownerSnapshots[$relation->getName()] = $branch->getOwners();
		$branch->setRows([]);
		LifecycleEvents::$referenceSnapshots[] = $branch->getReferences($relation->getDefinition()->getInnerKeys());
	}
}

final class ExecutingLifecycleLoader extends LifecycleTestLoader
{
	public function fetch(Load $branch): ?Closure
	{
		$this->prepareSeparateQuery($branch);

		return $this->loadData(...);
	}

	public function loadData(Load $branch): void
	{
		if (LifecycleEvents::$crossFetchHook !== null) {
			(LifecycleEvents::$crossFetchHook)($branch);
		}
		LifecycleEvents::$ownerSnapshots[$branch->getSelection()->getName()] = $branch->getOwners();
		$columns = $branch->getColumns();
		LifecycleEvents::$columnSnapshots[$branch->getSelection()->getName()] = $columns;
		LifecycleEvents::$querySnapshots[$branch->getSelection()->getName()] = $branch->getQuery();
		LifecycleEvents::$extractSnapshot = $branch->extract([
			$columns['id'] => 10,
			$columns['title'] => null,
			$columns['userId'] => 1,
		]);
		$branch->setRows($branch->getQuery()->fetchAll());
	}
}

class NestedPostsLoader extends AbstractLoader
{
	public function fetch(Load $branch): ?Closure
	{
		$relation = $branch->getSelection();
		LifecycleEvents::$branches[$relation->getName()] = $branch;
		$query = new SelectQuery($relation->getCollection(), new NestedLifecycleExecutor());
		$branch->bindSource($query);
		$branch->requireFields(['id', 'userId']);
		$branch->requireOwnerFields(['id']);

		return $this->loadData(...);
	}

	public function loadData(Load $branch): void
	{
		LifecycleEvents::$columnSnapshots[$branch->getSelection()->getName()] = $branch->getColumns();
		LifecycleEvents::$querySnapshots[$branch->getSelection()->getName()] = $branch->getQuery();
		$branch->setRows($branch->getQuery()->fetchAll());
	}
}

final class NestedAuthorLoader extends AbstractLoader
{
	public function fetch(Load $branch): ?Closure
	{
		$relation = $branch->getSelection();
		LifecycleEvents::$branches[$relation->getName()] = $branch;
		$queryRelation = $branch->getQueryRelation();
		$this->joinByKeys($queryRelation);
		$branch->bindSource($queryRelation);
		$branch->requireFields(['id']);
		$branch->requireOwnerFields(['authorId']);

		return null;
	}
}

final class RootFieldRequirementLoader extends LifecycleTestLoader
{
	public function fetch(Load $branch): ?Closure
	{
		LifecycleEvents::$plannedRootColumns = $branch->requireOwnerFields(['name']);
		$this->prepareSeparateQuery($branch);

		return $this->loadData(...);
	}

	public function loadData(Load $branch): void
	{
		$branch->setRows([]);
		LifecycleEvents::$referenceSnapshots[] = $branch->getReferences(
			$branch->getSelection()->getDefinition()->getInnerKeys(),
		);
	}
}

final class HiddenRootFieldRequirementLoader extends LifecycleTestLoader
{
	public function fetch(Load $branch): ?Closure
	{
		LifecycleEvents::$plannedRootColumns = $branch->requireOwnerFields(['secret']);
		$this->prepareSeparateQuery($branch);

		return $this->loadData(...);
	}

	public function loadData(Load $branch): void
	{
		$branch->setRows([]);
		LifecycleEvents::$referenceSnapshots[] = $branch->getReferences(
			$branch->getSelection()->getDefinition()->getInnerKeys(),
		);
	}
}

final class JoinedProfileLoader extends AbstractLoader
{
	public function fetch(Load $branch): ?Closure
	{
		$relation = $branch->getSelection();
		$queryRelation = $branch->getQueryRelation();
		$this->joinByKeys($queryRelation);
		$branch->bindSource($queryRelation);
		LifecycleEvents::$attachmentModes[$relation->getName()] = $branch->getQuery() === $relation->getQuery();
		$branch->requireFields(['id', 'userId']);
		$branch->requireOwnerFields(['id']);

		return null;
	}

	public function load(Load $branch): void
	{
		foreach ($branch->getRows() as $row) {
			$profile = $branch->putRow($row);
			if ($profile !== null) {
				LifecycleEvents::$referenceSnapshots[] = $profile->getFields()['id'];
			}
		}
	}
}

final class SeparateNestedPostsLoader extends NestedPostsLoader
{
	public function fetch(Load $branch): ?Closure
	{
		$relation = $branch->getSelection();
		LifecycleEvents::$branches[$relation->getName()] = $branch;
		$query = new SelectQuery($relation->getCollection(), new NestedAttachmentExecutor());
		$branch->bindSource($query);
		$branch->requireFields(['id', 'userId']);
		$branch->requireOwnerFields(['id']);

		return $this->loadData(...);
	}
}

final class NestedCommentsLoader extends LifecycleTestLoader
{
	public function fetch(Load $branch): ?Closure
	{
		$relation = $branch->getSelection();
		$query = new SelectQuery($relation->getCollection(), new NestedAttachmentExecutor());
		$branch->bindSource($query);
		$branch->requireFields($relation->getCollection()->getPrimaryKey());
		$branch->requireFields($relation->getFixedDefinition()->getOuterKeys());
		$branch->requireOwnerFields($relation->getDefinition()->getInnerKeys());

		return $this->loadData(...);
	}

	public function loadData(Load $branch): void
	{
		$branch->setRows($branch->getQuery()->fetchAll());
	}
}

final class BoundaryParentLoader extends LifecycleTestLoader
{
	public function fetch(Load $branch): ?Closure
	{
		$relation = $branch->getSelection();
		LifecycleEvents::$events[] = 'load:' . $relation->getName();
		$query = new SelectQuery($relation->getCollection(), new MultiPassBoundaryExecutor());
		$branch->bindSource($query);
		$branch->requireFields($relation->getCollection()->getPrimaryKey());
		$branch->requireFields($relation->getFixedDefinition()->getOuterKeys());
		$branch->requireOwnerFields($relation->getDefinition()->getInnerKeys());

		return $this->loadData(...);
	}

	public function loadData(Load $branch): void
	{
		$relation = $branch->getSelection();
		LifecycleEvents::$events[] = 'loadPivot:' . $relation->getName() . ':start';
		$branch->setRows($branch->getQuery()->fetchAll());
		LifecycleEvents::$events[] = 'loadPivot:' . $relation->getName() . ':after-execute';
		LifecycleEvents::$events[] = 'loadTargets:' . $relation->getName();
	}
}

final class BoundaryChildLoader extends LifecycleTestLoader
{
	public function fetch(Load $branch): ?Closure
	{
		$relation = $branch->getSelection();
		LifecycleEvents::$events[] = 'load:' . $relation->getName();
		$query = new SelectQuery($relation->getCollection(), new MultiPassBoundaryExecutor());
		$branch->bindSource($query);
		$branch->requireFields($relation->getCollection()->getPrimaryKey());
		$branch->requireFields($relation->getFixedDefinition()->getOuterKeys());
		$branch->requireOwnerFields($relation->getDefinition()->getInnerKeys());

		return $this->loadData(...);
	}

	public function loadData(Load $branch): void
	{
		$relation = $branch->getSelection();
		LifecycleEvents::$events[] = 'loadData:' . $relation->getName();
		$branch->setRows($branch->getQuery()->fetchAll());
	}
}

final class PublishedPosts extends AbstractLoader
{
	public function fetch(Load $load): ?Closure
	{
		$posts = $this->newQuery($load);
		$posts->where($posts->published->eq(true));

		return $this->fetchMany($load, $posts);
	}
}

final class DynamicDeferredPostsLoader implements LoaderInterface
{
	public function fetch(Load $load): ?Closure
	{
		return static function (Load $load): array {
			$owners = $load->getReferences();
			if ($owners === []) {
				return [];
			}
			$query = $load->getSelection()->getQuery()->related($load->getCollection());

			return $query->where(x()->in($query->userId, $owners))->fetchAll();
		};
	}

	public function load(Load $load): void
	{
		foreach ($load->getRows() as $row) {
			$row['title'] = 'Dynamic ' . $row['title'];
			$load->put($row);
		}
	}
}

final class SharedPostsRelation extends AbstractRelation
{
	public function getCardinality(): RelationCardinality
	{
		return RelationCardinality::MANY;
	}
}

final class DirectAttachDynamicPostsLoader implements LoaderInterface
{
	public function fetch(Load $load): ?Closure
	{
		LifecycleEvents::$branches[$load->getSelection()->getName()] = $load;
		$load->setRows([['id' => 10, 'authorId' => 7, 'title' => 'Dynamic Hello']]);

		return null;
	}

	public function load(Load $load): void
	{
		LifecycleEvents::$requiredSnapshots[$load->getSelection()->getName()] = $load->getRequiredFieldNames();
		foreach ($load->getRows() as $fields) {
			foreach ($load->getOwners() as $owner) {
				$load->put($fields, owner: $owner);
			}
		}
	}
}

final class DynamicDescendantExecutor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		$rows = match ($query->getCollection()->getName()) {
			'users' => [
				['id' => 1, 'name' => 'Ada'],
				['id' => 2, 'name' => 'Grace'],
			],
			'posts' => [
				['id' => 10, 'userId' => 1, 'authorId' => 7, 'title' => 'Hello'],
			],
			'authors' => [
				['id' => 7, 'name' => 'Ana'],
			],
			'comments' => [
				['id' => 100, 'postId' => 10, 'body' => 'Hi'],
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

final class FilePosts implements LoaderInterface
{
	public function fetch(Load $load): ?Closure
	{
		LifecycleEvents::$branches['posts'] = $load;

		return static function (Load $load): Closure {
			$owners = $load->getReferences();
			$catalog = $owners === [] ? [] : json_decode(file_get_contents(__DIR__ . '/posts.json'), true, flags: JSON_THROW_ON_ERROR);
			$matches = array_filter($catalog, static fn ($row) => in_array($row['userId'], $owners, true));
			$load->save('catalog', $matches);
			foreach ($matches as $row) {
				$load->put(['id' => $row['id'], 'userId' => $row['userId']]);
			}

			return static fn (Load $load): array => $load->get('catalog');
		};
	}

	public function load(Load $load): void
	{
		foreach ($load->getRows() as $row) {
			$load->put(['id' => $row['id'], 'title' => $row['title'], 'authorId' => $row['authorId']]);
		}
	}
}

final class SharedInput implements LoaderInterface
{
	public static WeakReference $token;

	public function fetch(Load $load): ?Closure
	{
		$name = $load->getSelection()->getName();
		LifecycleEvents::$branches[$name] = $load;
		if ($name === 'peers' || $name === 'copy') {
			return null;
		}
		$load->save('local', null);
		switch ($name) {
			case 'chunks':
				$load->setBatches((static function () {
					foreach (array_chunk(range(1, 201), 100) as $chunk) {
						yield (static function () use ($chunk) {
							if ($chunk[0] !== 1 && self::$token->get() !== null) {
								throw new RuntimeException('Previous batch still retained.');
							}
							$token = new stdClass();
							self::$token = WeakReference::create($token);
							foreach ($chunk as $id) {
								yield 0 => [$id, $token];
							}
						})();
					}
				})());

				break;
			case 'once':
				return static function (Load $load): void {
					$load->setRows([[count(LifecycleEvents::$referenceSnapshots['chunks'])]]);
				};
			case 'transform':
				return null;
			case 'unfinished':
				$load->bindSource($load->getSelection()->getQuery()->related($load->getCollection()));

				return null;
			case 'ambiguous':
				return static function (Load $load): array {
					$load->setRows([]);

					return [];
				};
			case 'invalid':
				return static fn () => 123;
			case 'forgotten':
				return static fn () => null;
			case 'stalled':
				return $this->again(...);
			case 'partial':
				$load->setRows([['id' => 10, 'userId' => 1]]);

				break;
			case 'first':
			case 'throwing':
				$load->setRows((static function () use ($name) {
					$token = new stdClass();
					self::$token = WeakReference::create($token);
					yield 0 => [1, $token];
					if ($name === 'throwing') {
						throw new RuntimeException('generator failed');
					}
					yield 0 => [2, $token];
				})());

				break;
			case 'explicitEmpty':
				$load->setRows([]);

				break;
			case 'empty':
				return static function (): iterable {
					yield from [];
				};
			case 'returned':
				return static function (): iterable {
					yield 0 => [5];
					yield 0 => [6];
				};
			case 'closer':
				return static function (Load $load): void {
					if (self::$token->get() !== null) {
						throw new RuntimeException('Unrelated branch retained a row.');
					}
					$load->setRows([[3]]);
				};
			default:
				$load->setRows([[4]]);
		}

		return null;
	}

	private function again(): Closure
	{
		return $this->again(...);
	}

	public function load(Load $load): void
	{
		if ($load->getSelection()->getName() === 'lateBatches') {
			$load->setBatches([]);

			return;
		}
		if ($load->getSelection()->getName() === 'transform') {
			$load->setRows(array_map(static fn ($row) => [$row[0] + 1], $load->getRows()));
		}
		if ($load->getSelection()->getName() === 'partial') {
			foreach ($load->getRows() as $fields) {
				$load->put($fields);
			}

			return;
		}
		if ($load->getSelection()->getName() === 'peers' && $load->has('local')) {
			throw new RuntimeException('Saved values must stay local.');
		}
		LifecycleEvents::$referenceSnapshots[$load->getLabel()] ??= [];
		array_push(LifecycleEvents::$referenceSnapshots[$load->getLabel()], ...array_column($load->getRows(), 0));
	}
}

final class KeylessThroughLoader implements LoaderInterface
{
	public function fetch(Load $load): ?Closure
	{
		return static function (Load $load): array {
			$owners = $load->getReferences();

			return in_array(1, $owners, true)
				? [
					['postId' => 1, 'tagId' => 10],
					['postId' => 1, 'tagId' => 10],
					['postId' => 1, 'tagId' => 20],
				]
				: [];
		};
	}

	public function load(Load $load): void
	{
		foreach ($load->getRows() as $fields) {
			$load->put($fields);
		}
	}
}

final class AllocatedColumnPostsLoader extends AbstractLoader
{
	public function fetch(Load $load): ?Closure
	{
		$query = $this->newQuery($load);
		$load->bindSource($query);
		$load->save('markerAlias', $load->allocateColumn(x()->literal('tagged')));

		return fn (Load $load): array => $load->getQuery()->fetchAll();
	}

	public function load(Load $load): void
	{
		$alias = $load->get('markerAlias');
		foreach ($load->getRows() as $row) {
			LifecycleEvents::$events[] = $row[$alias];
			$load->putRow($row);
		}
	}
}

final class AllocatedColumnExecutor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		$rows = $query->getCollection()->getName() === 'users'
			? [['id' => 1, 'name' => 'Ada']]
			: [['id' => 10, 'userId' => 1, 'title' => 'Hello']];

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

final class AtomicPivotStepZeroLoader implements LoaderInterface
{
	public function fetch(Load $load): ?Closure
	{
		$load->setRows([['id' => 100, 'postId' => 1, 'tagId' => 10]]);

		return null;
	}

	public function load(Load $load): void
	{
		foreach ($load->getRows() as $fields) {
			$load->put($fields);
		}
	}
}

final class AtomicFailingStepOneLoader implements LoaderInterface
{
	public function fetch(Load $load): ?Closure
	{
		LifecycleEvents::$retainedLoads[] = $load;

		return static function (): array {
			throw new RuntimeException('step 1 failed');
		};
	}

	public function load(Load $load): void
	{
	}
}

final class MultiStepRetainStepZeroLoader implements LoaderInterface
{
	public function fetch(Load $load): ?Closure
	{
		LifecycleEvents::$retainedLoads[] = $load;
		$load->setRows([['id' => 100, 'postId' => 1, 'tagId' => 10]]);

		return null;
	}

	public function load(Load $load): void
	{
		foreach ($load->getRows() as $fields) {
			$load->put($fields);
		}
	}
}

final class MultiStepRetainStepOneLoader implements LoaderInterface
{
	public function fetch(Load $load): ?Closure
	{
		LifecycleEvents::$retainedLoads[] = $load;
		$load->setRows([['id' => 10, 'name' => 'PHP']]);

		return null;
	}

	public function load(Load $load): void
	{
		foreach ($load->getRows() as $fields) {
			$load->put($fields);
		}
	}
}

final class ReferencesProbeLoader implements LoaderInterface
{
	public function fetch(Load $load): ?Closure
	{
		$load->requireOwnerFields(['code', 'tenant', 'slug', 'meta']);

		return static function (Load $load): array {
			LifecycleEvents::$referenceSnapshots['empty'] = $load->getReferences([]);
			LifecycleEvents::$referenceSnapshots['single'] = $load->getReferences(['code']);
			LifecycleEvents::$referenceSnapshots['composite'] = $load->getReferences(['tenant', 'slug']);

			try {
				$load->getReferences(['missing']);
			} catch (LoadRuntimeException $error) {
				LifecycleEvents::$referenceSnapshots['missing'] = $error;
			}

			LifecycleEvents::$referenceSnapshots['json'] = $load->getReferences(['meta']);

			return [];
		};
	}

	public function load(Load $load): void
	{
	}
}

final class GcProbeStepZeroLoader implements LoaderInterface
{
	public function fetch(Load $load): ?Closure
	{
		LifecycleEvents::$retainedLoads[] = $load;
		$saved = new stdClass();
		$batch = new stdClass();
		LifecycleEvents::$retainedSaved = WeakReference::create($saved);
		LifecycleEvents::$retainedBatch = WeakReference::create($batch);
		$load->save('scratch', $saved);
		$load->setBatches([
			[['id' => 100, 'postId' => 1, 'tagId' => 10, 'token' => $batch]],
		]);

		return null;
	}

	public function load(Load $load): void
	{
		foreach ($load->getRows() as $row) {
			$record = $load->put(['id' => $row['id'], 'postId' => $row['postId'], 'tagId' => $row['tagId']]);
			LifecycleEvents::$retainedRecord = WeakReference::create($record);
		}
	}
}
