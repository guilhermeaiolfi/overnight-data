<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query;

use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Relation\FetchMapping;
use ON\Data\Query\Relation\KeyPairCollector;
use ON\Data\Query\Relation\Loader\AbstractLoader;
use ON\Data\Query\Relation\Loader\BelongsToLoader;
use ON\Data\Query\Relation\Loader\HasManyLoader;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\Relation\RelationLoadBranch;
use ON\Data\Query\Relation\ResultRecord;
use ON\Data\Query\Relation\RootLoadBranch;
use ON\Data\Query\SelectQuery;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\ON\Data\Support\StubQueryRowProjector;

final class LoadRuntimeLifecycleTest extends TestCase
{
	protected function tearDown(): void
	{
		LifecycleEvents::$events = [];
		LifecycleEvents::$referenceSnapshots = [];
		LifecycleEvents::$attachmentModes = [];
		LifecycleEvents::$plannedRootColumns = [];
		LifecycleEvents::$branches = [];
	}

	public function testLoadDataRunsAfterParentRowsAreIngested(): void
	{
		$users = new SelectQuery($this->makeBasicRegistry(LifecycleRecordingLoader::class)->getCollection('users'), new LifecycleExecutor());
		$users->posts->separate();

		$users->fetchAll();

		self::assertSame(['load:posts', 'loadData:posts'], LifecycleEvents::$events);
		self::assertSame([['id' => 1]], LifecycleEvents::$referenceSnapshots[0]);
	}

	public function testDescendantRequiredFieldsArePresentInParentBranchColumns(): void
	{
		$users = new SelectQuery($this->makeNestedRegistry()->getCollection('users'), new NestedLifecycleExecutor());
		$users->posts->author->separate();
		$users->fetchAll();

		$columns = array_keys(LifecycleEvents::$branches['posts']->getColumns());
		sort($columns);

		self::assertSame(['authorId', 'id', 'title', 'userId'], $columns);
	}

	public function testFetchMappingPlansPublicAndRequiredColumnsWithoutDuplicates(): void
	{
		$executor = new LifecycleExecutor();
		$users = new SelectQuery($this->makeBasicRegistry(ExecutingLifecycleLoader::class)->getCollection('users'), $executor);
		$users->posts->select('title');
		$runtime = new LoadRuntime($users, $executor, $users->projection());

		self::assertSame([[
			'id' => 1, 'name' => 'Ada',
			'posts' => [['title' => 'Hello']],
		]], $runtime->fetchAll());

		$branch = LifecycleEvents::$branches['posts'];
		$mapping = $runtime->getFetchMapping();
		self::assertInstanceOf(FetchMapping::class, $mapping);
		self::assertSame(['title', 'id', 'userId'], array_keys($branch->getColumns()));
		$id = $branch->getColumns()['id'];
		$title = $branch->getColumns()['title'];
		self::assertSame(['id' => 10], $branch->extractRow([$id => 10]));
		self::assertSame(['title' => null, 'id' => 10], $branch->extractRow([$id => 10, $title => null]));
		self::assertCount(3, $mapping->getExpressionsForQuery($branch->getQuery()));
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
		$schema = $query->projection()->getRelation('tags')->getRelatedSchema();
		$branch = new RelationLoadBranch($tags, new RootLoadBranch($query), $tags->getLoader());
		$branch->setRepresentationSchema($schema);
		$target = new SelectQuery($tags->getCollection());
		$runtime = new LoadRuntime($query, new LifecycleExecutor());
		$runtime->setQueryContext($branch, $target, $target);
		$read = $runtime->mapIntermediate($branch, $tags->getDefinition(), $target->join($registry->getCollection('links')));
		$mapping = $runtime->getFetchMapping();
		$mapping->planBranch($branch, $schema);
		$columns = $mapping->columnsFor($branch, $schema->getField('rank')->getSourcePathKey());
		$values = ['id' => 55, 'post' => 9, 'tag' => 4, 'position' => 3];
		$row = [$branch->getColumns()['id'] => 4];
		foreach ($values as $name => $value) {
			$row[$columns[$name]] = $value;
		}
		self::assertCount(5, $mapping->getExpressionsForQuery($target));
		self::assertSame(['id' => 4], $branch->extractRow($row));
		self::assertEquals($values, $read($row));

		$this->expectException(RelationLoaderException::class);
		$runtime->mapIntermediate($branch, $tags->getDefinition(), $target->join($registry->getCollection('posts')));
	}

	public function testRelationLoadBranchNoLongerKeepsLegacySelectionOrParserProperties(): void
	{
		$reflection = new ReflectionClass(RelationLoadBranch::class);

		foreach (['parserFieldMap', 'publicFieldMap', 'parserFields', 'publicFieldOrder', 'selections', 'continuationMethod', 'continuationQuery', 'node', 'publicPayloadChild'] as $property) {
			self::assertFalse($reflection->hasProperty($property), $property);
		}
	}

	public function testRelationLoadBranchNoLongerExposesParserAndPublicFieldProxyMethods(): void
	{
		self::assertFalse(method_exists(RelationLoadBranch::class, 'getParserFields'));
		self::assertFalse(method_exists(RelationLoadBranch::class, 'getPublicFields'));
		self::assertFalse(method_exists(RelationLoadBranch::class, 'getSelections'));
		self::assertFalse(method_exists(RelationLoadBranch::class, 'setContinuation'));
		self::assertFalse(method_exists(RelationLoadBranch::class, 'getNode'));
		self::assertFalse(method_exists(RelationLoadBranch::class, 'hasNode'));
		self::assertFalse(method_exists(RelationLoadBranch::class, 'getRemapColumns'));
	}

	public function testLoadRuntimeSeparatesPublicOutputFromFetchedRows(): void
	{
		$executor = new LifecycleExecutor();
		$users = new SelectQuery($this->makeBasicRegistry(ExecutingLifecycleLoader::class)->getCollection('users'), $executor);
		$users->select($users->name);
		$users->posts->select('title')->separate();
		$runtime = new LoadRuntime($users, $executor, $users->projection());
		$fetched = [];
		$rows = $runtime->fetchRows(false, $fetched);
		self::assertSame([], $fetched);
		foreach ($rows as $index => $public) {
			self::assertSame(['name' => 'Ada', 'posts' => [['title' => 'Hello']]], $public);
			self::assertCount($index + 1, $fetched);
		}
		$row = $fetched[0];
		self::assertSame(['' => ['name' => 'Ada', 'id' => 1]], $row->sources);
		self::assertSame(['' => ['title' => 'Hello', 'id' => 10]], $row->relations['posts'][0]->sources);
	}

	public function testTopLevelRelationBranchesUseTheRootBranchAsParent(): void
	{
		$users = new SelectQuery($this->makeBasicRegistry(LifecycleRecordingLoader::class)->getCollection('users'), new LifecycleExecutor());
		$users->posts->separate();
		$users->fetchAll();
		$branch = LifecycleEvents::$branches['posts'];
		$rootBranch = $branch->getParent();

		self::assertInstanceOf(RootLoadBranch::class, $rootBranch);
		self::assertInstanceOf(RelationLoadBranch::class, $branch);
		self::assertSame([$branch], $rootBranch->getChildren());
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
		$users = new SelectQuery($this->makeRootRequirementRegistry()->getCollection('users'), new LifecycleExecutor());
		$users->posts->separate();
		$users->select($users->name);
		$users->fetchAll();
		$rootBranch = LifecycleEvents::$branches['posts']->getParent();

		self::assertArrayHasKey('name', $rootBranch->getColumns());
		self::assertContains('name', LifecycleEvents::$plannedRootColumns);
		self::assertSame([[['name' => 'Ada']]], LifecycleEvents::$referenceSnapshots);
	}

	public function testFetchSuppliesRepresentationSchemaToLoaderBranches(): void
	{
		$users = new SelectQuery($this->makeBasicRegistry(LifecycleRecordingLoader::class)->getCollection('users'), new LifecycleExecutor());
		$users->posts->separate();
		$users->select($users->name);
		$users->fetchAll();
		$schema = $users->getFetchSchema();
		$posts = LifecycleEvents::$branches['posts'];
		$rootBranch = $posts->getParent();

		self::assertNotNull($schema);
		self::assertSame($schema, $rootBranch->getRepresentationSchema());
		self::assertSame(
			$schema->getRelation('posts')->getRelatedSchema(),
			$posts->getRepresentationSchema(),
		);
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
		$users = new SelectQuery($this->makeHiddenRootRequirementRegistry()->getCollection('users'), new HiddenRootRequirementExecutor());
		$users->posts->separate();
		self::assertSame([[
			'id' => 1,
			'name' => 'Ada',
			'posts' => [],
		]], $users->fetchAll());
		$rootBranch = LifecycleEvents::$branches['posts']->getParent();
		self::assertArrayHasKey('secret', $rootBranch->getColumns());
		self::assertSame(['secret'], LifecycleEvents::$plannedRootColumns);
		self::assertSame([[['secret' => 'shh']]], LifecycleEvents::$referenceSnapshots);
	}

	public function testRootFieldRequirementsReuseExistingOwnFieldColumnInFetchMapping(): void
	{
		$users = new SelectQuery($this->makeRootRequirementRegistry()->getCollection('users'), new AliasedRootSelectionExecutor());
		$users->posts->separate();
		$users->select($users->name->as('title'));
		$rows = $users->fetchAll();
		$rootBranch = LifecycleEvents::$branches['posts']->getParent();
		$columns = $rootBranch->getColumns();

		self::assertSame(['name' => 'c0', 'id' => 'c4'], $columns);
		self::assertSame(['name'], LifecycleEvents::$plannedRootColumns);
		self::assertSame([[['name' => 'Ada']]], LifecycleEvents::$referenceSnapshots);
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
		$branch = LifecycleEvents::$branches['posts'];
		self::assertContains('title', $branch->getRequiredFieldNames());
		self::assertContains('authorId', $branch->getRequiredFieldNames());
		self::assertSame([
			'post.title' => 'Dynamic Hello',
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
		$users = new SelectQuery(
			$this->makeDynamicDescendantRegistry(DirectAttachDynamicPostsLoader::class)->getCollection('users'),
			new DynamicDescendantExecutor(),
		);
		$users->posts->select('title');
		$users->posts->comments->select('body');

		$rows = $users->fetchAll();

		self::assertCount(1, LifecycleEvents::$branches['posts']->getRecords());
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
		$runtime = new LoadRuntime($users, $executor, $users->projection());
		$rows = $runtime->fetchAll();

		$rootBranch = LifecycleEvents::$branches['posts']->getParent();
		$idAlias = $rootBranch->getColumns()['id'];
		$expressions = $runtime->getFetchMapping()->getExpressionsForQuery($users);

		self::assertSame([['name' => 'Ada', 'posts' => []]], $rows);
		self::assertArrayHasKey($idAlias, $expressions);
	}

	public function testReadOnlyLoadRuntimeSkipsImplicitFlatIdentityColumnsAndFetchedRows(): void
	{
		$executor = new NestedLifecycleExecutor();
		$users = new SelectQuery($this->makeNestedRegistry()->getCollection('users'), $executor);
		$users->select($users->id, $users->name);
		$users->posts->select($users->posts->title, $users->posts->author->name->as('authorName'))->separate();

		$runtime = new LoadRuntime($users, $executor, $users->projection(), includeIdentity: false);
		$fetched = null;
		$rows = iterator_to_array($runtime->fetchRows(false, $fetched));

		self::assertSame([[
			'id' => 1,
			'name' => 'Ada',
			'posts' => [[
				'title' => 'Hello',
				'authorName' => 'Ana',
			]],
		]], $rows);
		self::assertNull($fetched);

		$postsBranch = LifecycleEvents::$branches['posts'];
		$postExpressions = $runtime->getFetchMapping()->getExpressionsForQuery($postsBranch->getQuery());
		$selectedFields = array_map(
			static fn ($expression): string => $expression->getSelectionKey(),
			$postExpressions,
		);
		self::assertContains('title', $selectedFields);
		self::assertNotContains('author.id', $selectedFields);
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
	/** @var array<string, RelationLoadBranch> */
	public static array $branches = [];

	/** @var list<string> */
	public static array $events = [];

	/** @var list<mixed> */
	public static array $referenceSnapshots = [];

	/** @var array<string, bool> */
	public static array $attachmentModes = [];

	/** @var list<string> */
	public static array $plannedRootColumns = [];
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
	protected function prepareSeparateQuery(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();
		$definition = $relation->getDefinition();
		LifecycleEvents::$branches[$relation->getName()] = $branch;
		$query = new SelectQuery($relation->getCollection(), new LifecycleExecutor());
		$runtime->collectWith($branch, new KeyPairCollector($definition->getInnerKeys(), $definition->getOuterKeys()));
		$runtime->setQueryContext($branch, $query, $query);
		LifecycleEvents::$attachmentModes[$relation->getName()] = $branch->isJoinedAttachment();
		$branch->requireFields($relation->getCollection()->getPrimaryKey());
		$branch->requireFields($definition->getOuterKeys());
		$branch->getParent()->requireFields($definition->getInnerKeys());
	}
}

final class LifecycleRecordingLoader extends LifecycleTestLoader
{
	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();
		LifecycleEvents::$events[] = 'load:' . $relation->getName();
		$this->prepareSeparateQuery($branch, $runtime);
		$runtime->continueWith($branch, $this->loadData(...));
	}

	public function loadData(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();
		LifecycleEvents::$events[] = 'loadData:' . $relation->getName();
		LifecycleEvents::$referenceSnapshots[] = $branch->getParent()->getDistinctKeyValues($relation->getDefinition()->getInnerKeys());
	}
}

final class ExecutingLifecycleLoader extends LifecycleTestLoader
{
	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$this->prepareSeparateQuery($branch, $runtime);
		$runtime->continueWith($branch, $this->loadData(...));
	}

	public function loadData(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$runtime->execute($branch, $branch->getQuery());
	}
}

class NestedPostsLoader extends AbstractLoader
{
	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();
		LifecycleEvents::$branches[$relation->getName()] = $branch;
		$query = new SelectQuery($relation->getCollection(), new NestedLifecycleExecutor());
		$runtime->collectWith($branch, new KeyPairCollector(['id'], ['userId']));
		$runtime->setQueryContext($branch, $query, $query);
		$branch->requireFields(['id', 'userId']);
		$branch->getParent()->requireFields(['id']);
		$runtime->continueWith($branch, $this->loadData(...));
	}

	public function loadData(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$runtime->execute($branch, $branch->getQuery());
	}
}

final class NestedAuthorLoader extends AbstractLoader
{
	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();
		LifecycleEvents::$branches[$relation->getName()] = $branch;
		$queryRelation = $runtime->getQueryRelation($branch);
		$runtime->collectWith($branch, new KeyPairCollector(['authorId'], ['id']));
		$runtime->setQueryContext($branch, $queryRelation->getQuery(), $this->joinByKeys($queryRelation), $queryRelation);
		$branch->requireFields(['id']);
		$branch->getParent()->requireFields(['authorId']);
	}
}

final class RootFieldRequirementLoader extends LifecycleTestLoader
{
	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		LifecycleEvents::$plannedRootColumns = $branch->getParent()->requireFields(['name']);
		$this->prepareSeparateQuery($branch, $runtime);
		$runtime->continueWith($branch, $this->loadData(...));
	}

	public function loadData(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		LifecycleEvents::$referenceSnapshots[] = $branch->getParent()->getDistinctKeyValues(
			$branch->getRelationRef()->getDefinition()->getInnerKeys(),
		);
	}
}

final class HiddenRootFieldRequirementLoader extends LifecycleTestLoader
{
	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		LifecycleEvents::$plannedRootColumns = $branch->getParent()->requireFields(['secret']);
		$this->prepareSeparateQuery($branch, $runtime);
		$runtime->continueWith($branch, $this->loadData(...));
	}

	public function loadData(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		LifecycleEvents::$referenceSnapshots[] = $branch->getParent()->getDistinctKeyValues(
			$branch->getRelationRef()->getDefinition()->getInnerKeys(),
		);
	}
}

final class JoinedProfileLoader extends AbstractLoader
{
	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();
		$queryRelation = $runtime->getQueryRelation($branch);
		$runtime->collectWith($branch, new KeyPairCollector(['id'], ['userId']));
		$runtime->setQueryContext($branch, $queryRelation->getQuery(), $this->joinByKeys($queryRelation), $queryRelation);
		LifecycleEvents::$attachmentModes[$relation->getName()] = $branch->isJoinedAttachment();
		$branch->requireFields(['id', 'userId']);
		$branch->getParent()->requireFields(['id']);
		$runtime->continueWith($branch, static function (RelationLoadBranch $branch): void {
			$profile = $branch->members($branch->getParent()->getRecords()[0]);
			if ($profile instanceof ResultRecord) {
				LifecycleEvents::$referenceSnapshots[] = $profile->values()['id'];
			}
		});
	}
}

final class SeparateNestedPostsLoader extends NestedPostsLoader
{
	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();
		LifecycleEvents::$branches[$relation->getName()] = $branch;
		$query = new SelectQuery($relation->getCollection(), new NestedAttachmentExecutor());
		$runtime->collectWith($branch, new KeyPairCollector(['id'], ['userId']));
		$runtime->setQueryContext($branch, $query, $query);
		$branch->requireFields(['id', 'userId']);
		$branch->getParent()->requireFields(['id']);
		$runtime->continueWith($branch, $this->loadData(...));
	}
}

final class NestedCommentsLoader extends LifecycleTestLoader
{
	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();
		$query = new SelectQuery($relation->getCollection(), new NestedAttachmentExecutor());
		$runtime->collectWith($branch, new KeyPairCollector($relation->getDefinition()->getInnerKeys(), $relation->getFixedDefinition()->getOuterKeys()));
		$runtime->setQueryContext($branch, $query, $query);
		$branch->requireFields($relation->getCollection()->getPrimaryKey());
		$branch->requireFields($relation->getFixedDefinition()->getOuterKeys());
		$branch->getParent()->requireFields($relation->getDefinition()->getInnerKeys());
		$runtime->continueWith($branch, $this->loadData(...));
	}

	public function loadData(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$runtime->execute($branch, $branch->getQuery());
	}
}

final class BoundaryParentLoader extends LifecycleTestLoader
{
	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();
		LifecycleEvents::$events[] = 'load:' . $relation->getName();
		$query = new SelectQuery($relation->getCollection(), new MultiPassBoundaryExecutor());
		$runtime->collectWith($branch, new KeyPairCollector($relation->getDefinition()->getInnerKeys(), $relation->getFixedDefinition()->getOuterKeys()));
		$runtime->setQueryContext($branch, $query, $query);
		$branch->requireFields($relation->getCollection()->getPrimaryKey());
		$branch->requireFields($relation->getFixedDefinition()->getOuterKeys());
		$branch->getParent()->requireFields($relation->getDefinition()->getInnerKeys());
		$runtime->continueWith($branch, $this->loadData(...));
	}

	public function loadData(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();
		LifecycleEvents::$events[] = 'loadPivot:' . $relation->getName() . ':start';
		$runtime->execute($branch, $branch->getQuery());
		LifecycleEvents::$events[] = 'loadPivot:' . $relation->getName() . ':after-execute';
		LifecycleEvents::$events[] = 'loadTargets:' . $relation->getName();
	}
}

final class BoundaryChildLoader extends LifecycleTestLoader
{
	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();
		LifecycleEvents::$events[] = 'load:' . $relation->getName();
		$query = new SelectQuery($relation->getCollection(), new MultiPassBoundaryExecutor());
		$runtime->collectWith($branch, new KeyPairCollector($relation->getDefinition()->getInnerKeys(), $relation->getFixedDefinition()->getOuterKeys()));
		$runtime->setQueryContext($branch, $query, $query);
		$branch->requireFields($relation->getCollection()->getPrimaryKey());
		$branch->requireFields($relation->getFixedDefinition()->getOuterKeys());
		$branch->getParent()->requireFields($relation->getDefinition()->getInnerKeys());
		$runtime->continueWith($branch, $this->loadData(...));
	}

	public function loadData(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();
		LifecycleEvents::$events[] = 'loadData:' . $relation->getName();
		$runtime->execute($branch, $branch->getQuery());
	}
}

final class DynamicDeferredPostsLoader extends AbstractLoader
{
	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$branch->getParent()->requireFields(['id']);
		$runtime->continueWith($branch, $this->loadData(...));
	}

	public function loadData(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$query = $runtime->createQuery($branch->getCollection());

		$runtime->execute($branch, $query, static function (RelationLoadBranch $branch, array $row): ?ResultRecord {
			$id = $row['id'] ?? null;

			if (! is_scalar($id)) {
				return null;
			}

			$values = [
				'id' => $id,
				'title' => 'Dynamic ' . (string) ($row['title'] ?? ''),
			];

			foreach ($branch->getRequiredFieldNames() as $requiredField) {
				if (! array_key_exists($requiredField, $values) && array_key_exists($requiredField, $row)) {
					$values[$requiredField] = $row[$requiredField];
				}
			}

			$record = $branch->ingestRecord($values);

			foreach ($branch->getParent()->getRecords() as $parentRecord) {
				if (($row['userId'] ?? null) === ($parentRecord->values()['id'] ?? null)) {
					$branch->attach($parentRecord, $record);
				}
			}

			return $record;
		});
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
	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		LifecycleEvents::$branches[$branch->getRelationRef()->getName()] = $branch;
		$branch->getParent()->requireFields(['id']);
		$runtime->continueWith($branch, $this->loadData(...));
	}

	public function loadData(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		foreach ($branch->getParent()->getRecords() as $parentRecord) {
			$branch->attach(
				$parentRecord,
				$branch->ingestRecord([
					'id' => 10,
					'authorId' => 7,
					'title' => 'Dynamic Hello',
				]),
			);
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
