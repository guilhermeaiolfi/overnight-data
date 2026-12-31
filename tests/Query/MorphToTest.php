<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query;

use ON\Data\Behavior\BuiltinBehaviors;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\Database\Query\SelectExecutor;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\MorphToRelation;
use ON\Data\Definition\Relation\ReferenceSide;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Definition\Relation\RelationDefinition;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Definition\Relation\RelationSchemaResolverInterface;
use ON\Data\Definition\Relation\ResolvesRelationSchema;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Expression\DeferredRef;
use ON\Data\Query\Relation\Loader\MorphToLoader;
use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\DeferredRelationNode;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\RelationSelection;
use ON\Data\Schema\RepresentationSchema;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use stdClass;

final class MorphToTest extends TestCase
{
	public function testCustomLinksGroupByDestinationAndPairingAndResumeAtAnotherDeferredMember(): void
	{
		$defs = new Definitions();
		$comments = $defs->collection('comments')->primaryKey('id')->policy(AllowAllPolicy::class);
		$comments->field('id', 'int');
		$comments->field('kind', 'string');
		$comments->field('lookup', 'string')->column('key_type');
		$comments->field('subjectId', 'int')->column('subject_id');
		$comments->relation('subject', RoutedSubject::class)->innerKey('subjectId')
			->metadata('query.loader', MorphToLoader::class);
		foreach (['posts' => SubjectReadPolicy::class, 'videos' => AllowAllPolicy::class] as $name => $policy) {
			$target = $defs->collection($name)->primaryKey('id')->policy($policy);
			$target->field('id', 'int')->hidden(true);
			$target->field('code', 'int')->column('legacy_id')->hidden(true);
			$target->unique(['code']);
			$target->field('title', 'string');
			$target->field('role', 'string');
			$target->field('authorId', 'int');
			$target->relation('author', MorphToRelation::class)->discriminator('role')->innerKey('authorId')->targets(['user' => 'users']);
		}
		$users = $defs->collection('users')->primaryKey('id')->policy(AllowAllPolicy::class);
		$users->field('id', 'int');
		$users->field('name', 'string');
		$comments = Registry::fromArray($defs->build()->toArray())->getCollection('comments');
		$path = $comments->getRelation('subject')->getRelationPath();
		self::assertNull($path->fixedStep());
		self::assertSame(['kind', 'lookup', 'subjectId'], $path->inputFields());
		self::assertSame([], $path->navigationPath());
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE comments (id INTEGER PRIMARY KEY, kind TEXT, key_type TEXT, subject_id INTEGER)');
		$db->sql("INSERT INTO comments VALUES (1,'post','id',10),(2,'post','code',10),(3,'video','id',10),
			(4,'article','id',10),(5,'post',NULL,10),(6,'post','id',NULL)");
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, legacy_id INTEGER UNIQUE, title TEXT, role TEXT, authorId INTEGER)');
		$db->sql('CREATE TABLE videos (id INTEGER PRIMARY KEY, legacy_id INTEGER UNIQUE, title TEXT, role TEXT, authorId INTEGER)');
		$db->sql("INSERT INTO posts VALUES (10,11,'Post','user',1),(11,10,'Legacy','user',2)");
		$db->sql("INSERT INTO videos VALUES (10,11,'Video','user',2)");
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql("INSERT INTO users VALUES (1,'Ana'),(2,'Tom')");

		$executor = $this->recordingExecutor($db);
		$query = new SelectQuery($comments, $executor);
		$query->select('id')->orderBy($query->id->asc());
		$query->subject->select('title', $query->subject->author->name);
		$post = ['title' => 'Post', 'author' => ['name' => 'Ana']];
		$legacy = ['title' => 'Legacy', 'author' => ['name' => 'Tom']];
		$video = ['title' => 'Video', 'author' => ['name' => 'Tom']];
		self::assertSame([$post, $legacy, $video, $post, null, null], array_column($query->fetchAll(), 'subject'));
		self::assertSame(['comments', 'posts', 'users', 'posts', 'users', 'videos', 'users'], $executor->queries);

		$scoped = DataRuntime::fromDatabase($db)->forUser('reader')->query($query->getFetchSchema());
		$scoped->orderBy($scoped->id->asc());
		self::assertSame([$post, null, $video, $post, null, null], array_column($scoped->fetchAll(), 'subject'));
		$scoped->subject->select('code');
		$this->expectException(AccessDeniedException::class);
		$scoped->fetchAll();
	}

	#[TestWith(['kind'])]
	#[TestWith(['subjectId'])]
	public function testMissingSourceInputIsNotANullReference(string $missing): void
	{
		[$source, , $db] = $this->fixture(1);
		$executor = $this->createMock(QueryExecutorInterface::class);
		$executor->expects(self::once())->method('fetchAll')->willReturnCallback(static function (SelectQuery $query) use ($db, $missing): array {
			$rows = (new SelectExecutor($db))->fetchAll($query);
			foreach ($query->getSelections() as $item) {
				if ($item->getFieldRef()?->getName() === $missing) {
					unset($rows[0][$item->getSelectionKey()]);
				}
			}

			return $rows;
		});
		$query = new SelectQuery($source->getCollection(), $executor);
		$query->select('id', $query->subject);
		$this->expectException(LoadRuntimeException::class);
		$this->expectExceptionMessage($missing);
		$query->fetchAll();
	}

	#[TestWith([0, 1])]
	#[TestWith([1, 2])]
	#[TestWith([3, 3])]
	#[TestWith([100, 3])]
	public function testGroupedQueriesPreserveOwnersAndKeepTargetKeysPrivate(int $count, int $expected): void
	{
		[$query, $executor] = $this->fixture($count);
		$rows = $query->fetchAll();
		self::assertCount($expected, $executor->queries);
		self::assertCount($count, $rows);
		foreach ($rows as $i => $row) {
			$id = $count - $i;
			self::assertSame(['id' => $id, 'subject' => match ($id % 3) {
				1 => ['title' => 'Post 10'],
				2 => ['title' => 'Post 11'],
				0 => ['duration' => 60],
			}], $row);
		}
	}

	public function testCompositeReferencesUseTheWholeTupleUnderAnAlias(): void
	{
		$defs = new Definitions();
		$comments = $defs->collection('comments')->primaryKey('id');
		$comments->field('id', 'int');
		$comments->field('kind', 'string');
		$comments->field('area', 'string');
		$comments->field('subjectId', 'int')->column('subject_id');
		$comments->relation('subject', MorphToRelation::class)->discriminator('kind')
			->innerKey(['area', 'subjectId'])->targets(['post' => 'posts']);
		$posts = $defs->collection('posts')->primaryKey('region', 'id');
		$posts->field('region', 'string')->hidden(true);
		$posts->field('id', 'int');
		$posts->field('title', 'string');
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE comments (id INTEGER PRIMARY KEY, kind TEXT, area TEXT, subject_id INTEGER)');
		$db->sql('CREATE TABLE posts (region TEXT, id INTEGER, title TEXT, PRIMARY KEY (region, id))');
		$db->sql("INSERT INTO comments VALUES (1, 'post', 'A', 7), (2, 'post', 'B', 7), (3, 'post', 'C', 7)");
		$db->sql("INSERT INTO posts VALUES ('A', 7, 'First'), ('B', 7, 'Second')");
		$query = new SelectQuery($defs->build()->getCollection('comments'), new SelectExecutor($db));
		$query->select($query->id, $query->relation('subject', 'item'))->orderBy($query->id->asc());
		self::assertSame([
			['id' => 1, 'item' => ['id' => 7, 'title' => 'First']],
			['id' => 2, 'item' => ['id' => 7, 'title' => 'Second']],
			['id' => 3, 'item' => null],
		], $query->fetchAll());
	}

	public function testTargetScopeDoesNotRemoveTheOwner(): void
	{
		[$query] = $this->fixture(3, scoped: true);
		self::assertSame([['duration' => 60], null, ['title' => 'Post 10']], array_column($query->fetchAll(), 'subject'));
	}

	public function testUnknownTypeCannotSelectAnArbitraryRegisteredCollection(): void
	{
		[$query, $executor, $db] = $this->fixture(1);
		$db->sql("UPDATE comments SET kind = 'comments'");
		$this->expectException(RelationException::class);

		try {
			$query->fetchAll();
		} finally {
			self::assertSame(['comments'], $executor->queries);
		}
	}

	public function testRepeatedReadRegroupsEqualIdsWhenTheDiscriminatorChanges(): void
	{
		[$query, $executor, $db] = $this->fixture(1);
		self::assertSame('Post 10', $query->fetchAll()[0]['subject']['title']);
		$db->sql("UPDATE comments SET kind = 'video'");
		self::assertSame(60, $query->fetchAll()[0]['subject']['duration']);
		self::assertSame(['comments', 'posts', 'comments', 'videos'], $executor->queries);
	}

	public function testNullReferencesSkipResolutionAndKeepTheComment(): void
	{
		[$query, $executor, $db] = $this->fixture(2);
		$db->sql('UPDATE comments SET kind = NULL WHERE id = 1');
		$db->sql('UPDATE comments SET subject_id = NULL WHERE id = 2');
		self::assertSame([['id' => 2, 'subject' => null], ['id' => 1, 'subject' => null]], $query->fetchAll());
		self::assertSame(['comments'], $executor->queries);
	}

	public function testRuntimeMappingIsResolvedOncePerTypePerFetch(): void
	{
		RuntimeSubject::$resolved = [];
		[$query] = $this->fixture(100, dynamic: true);
		self::assertSame([], RuntimeSubject::$resolved);
		$rows = $query->to(stdClass::class)->fetchAll();
		self::assertSame('Post 10', $rows[0]->subject->title);
		self::assertSame(['post', 'video'], RuntimeSubject::$resolved);
		$query->fetchAll();
		self::assertSame(['post', 'video', 'post', 'video'], RuntimeSubject::$resolved);
	}

	public function testClearingTheDynamicRelationRestoresWritableScalars(): void
	{
		[$query, , $db] = $this->fixture(1);
		$session = new Session($db, $query->getCollection()->getRegistry());
		$original = $query->getRepresentationSchema();
		$copy = $query->copy();
		$copy->subject->clearSelection();
		$object = $copy->to(stdClass::class)->writable($session)->fetchOne();
		self::assertNotNull($session->representations->getRepresentation($object));

		$this->expectException(InvalidSchemaException::class);
		$original->assertWritable();
	}

	public function testWritableMorphSelectionFailsBeforeExecution(): void
	{
		[$query, $executor, $db] = $this->fixture(1);
		$session = new Session($db, $query->getCollection()->getRegistry());
		$this->expectException(InvalidSchemaException::class);

		try {
			$query->to(stdClass::class)->writable($session)->fetchAll();
		} finally {
			self::assertSame([], $executor->queries);
		}
	}

	public function testSoftDeletedDestinationIsHiddenByNestedBehavior(): void
	{
		$defs = new Definitions();
		$comments = $defs->collection('comments')->primaryKey('id');
		$comments->field('id', 'int');
		$comments->field('kind', 'string');
		$comments->field('subjectId', 'int');
		$comments->relation('subject', MorphToRelation::class)->discriminator('kind')->innerKey('subjectId')->targets(['post' => 'posts']);
		$defs->collection('posts')->primaryKey('id')->field('id', 'int');
		$defs->use(SoftDeletes::class);
		$container = BuiltinBehaviors::container();
		$registry = $defs->build();
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE comments (id INTEGER PRIMARY KEY, kind TEXT, subjectId INTEGER, deleted_at TEXT)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, deleted_at TEXT)');
		$db->sql("INSERT INTO comments VALUES (1, 'post', 7, NULL)");
		$db->sql("INSERT INTO posts VALUES (7, '2026-01-01')");
		$query = DataRuntime::fromDatabase($db, container: $container)->query($registry->getCollection('comments'));
		$query->select($query->id, $query->subject);
		self::assertSame(['id' => 1, 'subject' => null], $query->fetchOne(1));
	}

	public function testTargetPolicyLimitsRowsAndFieldsInDataRuntime(): void
	{
		[$source, , $db] = $this->fixture(2, policies: true);
		$query = DataRuntime::fromDatabase($db)->forUser('reader')->query($source->getCollection());
		$query->select($query->id, $query->subject)->orderBy($query->id->asc());
		self::assertSame([['id' => 1, 'subject' => ['title' => 'Post 10']], ['id' => 2, 'subject' => null]], $query->fetchAll());
		$db->sql("UPDATE comments SET kind = 'video'");
		$this->expectException(AccessDeniedException::class);
		$query->fetchAll();
	}

	public function testDetachedRuntimeUsesItsOwnExecutorAcrossDistinctKeyBatches(): void
	{
		[$query, $executor, $db] = $this->fixture(0);
		for ($i = 1; $i <= 101; ++$i) {
			$key = $i + 100;
			$db->sql("INSERT INTO comments VALUES ($i, 'post', $key)");
			$db->sql("INSERT INTO posts VALUES ($key, 'Post $key')");
		}
		$query->detach();
		$schema = $query->getRepresentationSchema();
		$rows = (new LoadRuntime($query, $executor, $schema))->fetchAll();
		self::assertFalse($query->isExecutable());
		self::assertSame(['comments', 'posts', 'posts'], $executor->queries);
		self::assertSame(['title' => 'Post 201'], $rows[0]['subject']);
		self::assertSame(['title' => 'Post 101'], $rows[100]['subject']);
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testUnsupportedOptionsFailBeforeQuery(bool $join): void
	{
		[$query, $executor] = $this->fixture(1);
		$join ? $query->subject->join() : $query->subject->limit(1);
		$this->expectException(RelationLoaderException::class);

		try {
			$query->fetchAll();
		} finally {
			self::assertSame([], $executor->queries);
		}
	}

	public function testDeferredReferencesShareOrdinaryMemberResolutionAndKeepSiblingsOnCopy(): void
	{
		[$query, , $db] = $this->fixture(3, deep: true);
		$subject = $query->subject;
		$country = $subject->author->company->country;
		self::assertInstanceOf(DeferredRef::class, $country->name);
		$subject->select($country->name, 'author.company.country.name', $country->id);
		self::assertCount(2, $subject->getSelections());
		$copy = $query->copy();
		$copy->fetchAll();
		$row = $copy->fetchOne(1);
		$values = $row['subject']['author']['company']['country'];
		self::assertSame('BR', $values['name']);
		self::assertArrayHasKey('id', $values);
		self::assertSame($row, DataRuntime::fromDatabase($db)->query($copy->getFetchSchema())->fetchOne(1));
	}

	public function testTaggedDynamicSelectionSharesTheParentNodeAndResolvesEachDestinationOnRead(): void
	{
		[$source, , $db] = $this->fixture(3);
		$query = DataRuntime::fromDatabase($db)->query($source->getCollection());
		$query->select('id', $query->selection(new RelationSelection('subject', []))->tag('target'));
		$node = $query->getSelections()->getByTag('target')[0]->getExpression();
		self::assertInstanceOf(DeferredRelationNode::class, $node);

		$copy = $query->copy();
		self::assertSame($node, $copy->getSelections()->getByTag('target')[0]->getExpression());
		self::assertSame(['id' => 1], $copy->withoutSelectionTag('target')->fetchOne(1));
		self::assertSame(['id' => 1, 'subject' => ['title' => 'Post 10']], $query->fetchOne(1));
		self::assertSame(['id' => 3, 'subject' => ['duration' => 60]], $query->fetchOne(3));
		self::assertSame([], $query->getRelationRefs());
	}

	public function testDeferredReferenceRequiresItsOwnParent(): void
	{
		[$query] = $this->fixture(1);
		$this->expectException(RelationSelectionException::class);
		$query->subject->select($query->copy()->subject->title);
	}

	public function testDeferredPathReusesTheDestinationBatchAndHidesIntermediateKeys(): void
	{
		[$query, $executor, $db] = $this->fixture(4, deep: true);
		$query->subject->select('author.company.country.name');
		$schema = $query->getRepresentationSchema();
		$subject = $schema->get('subject');
		self::assertInstanceOf(DeferredRelationNode::class, $subject);
		self::assertFalse($schema->hasRelation('subject'));
		self::assertSame(['author.company.country.name'], $subject->getDeferredPaths());
		self::assertSame(['kind', 'subjectId'], $subject->getRelationPath()->inputFields());
		$br = ['author' => ['company' => ['country' => ['name' => 'BR']]]];
		$pt = ['author' => ['company' => ['country' => ['name' => 'PT']]]];
		self::assertSame([$br, $pt, $br, $br], array_column($query->fetchAll(), 'subject'));
		self::assertSame($subject, $query->getRepresentationSchema()->get('subject'));
		self::assertSame(['comments', 'posts', 'videos'], $executor->queries);
		$reopened = DataRuntime::fromDatabase($db)->query($query->getFetchSchema());
		self::assertSame($pt, $reopened->fetchOne(3)['subject']);
		$executor->queries = [];
		for ($id = 12; $id <= 110; ++$id) {
			$db->sql("INSERT INTO posts VALUES ($id, 'Post', 1)");
			$db->sql("INSERT INTO comments VALUES ($id, 'post', $id)");
		}
		$query->detach();
		$rows = (new LoadRuntime($query, $executor, $schema))->fetchAll();
		self::assertFalse($query->isExecutable());
		self::assertCount(103, $rows);
		self::assertSame($br, $rows[0]['subject']);
		self::assertSame(['comments', 'posts', 'posts', 'videos'], $executor->queries);
	}

	public function testEachDestinationAndDescendantChecksItsOwnPolicy(): void
	{
		[$source, , $db] = $this->fixture(3, policies: true, deep: true);
		$query = DataRuntime::fromDatabase($db)->forUser('reader')->query($source->getCollection());
		$query->select($query->id)->orderBy($query->id->asc());
		$query->subject->select('author.company.country.name');
		self::assertSame([
			['author' => ['company' => ['country' => ['name' => 'BR']]]],
			null,
			['author' => ['company' => ['country' => ['name' => 'PT']]]],
		], array_column($query->fetchAll(), 'subject'));
		$query->subject->select($query->subject->author->company->country->id);
		$this->expectException(AccessDeniedException::class);
		$query->fetchAll();
	}

	public function testReusableSchemaResolvesSelectedFieldsAtTheDestination(): void
	{
		[$source, , $db] = $this->fixture(3);
		$schema = new RepresentationSchema($source->getCollection(), ['id', 'subject' => ['title']]);
		$query = DataRuntime::fromDatabase($db)->query($schema);
		self::assertSame(['id' => 1, 'subject' => ['title' => 'Post 10']], $query->fetchOne(1));
		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage("Cannot select 'title' on destination 'videos'");
		$query->fetchOne(3);
	}

	public function testAnExplicitFieldMustExistOnEveryEncounteredDestination(): void
	{
		[$query] = $this->fixture(3);
		$query->subject->select('title');
		self::assertSame(['title' => 'Post 10'], $query->fetchOne(1)['subject']);
		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage("Cannot select 'title' on destination 'videos'");
		$query->fetchAll();
	}

	public function testExplicitDestinationFieldsCannotBypassThePolicy(): void
	{
		[$source, , $db] = $this->fixture(1, policies: true);
		$query = DataRuntime::fromDatabase($db)->forUser('reader')->query($source->getCollection());
		$query->subject->select('secret');
		$this->expectException(AccessDeniedException::class);
		$query->fetchOne(1);
	}

	private function fixture(int $count, bool $scoped = false, bool $dynamic = false, bool $policies = false, bool $deep = false): array
	{
		$defs = new Definitions();
		$comments = $defs->collection('comments')->primaryKey('id');
		$comments->field('id', 'int');
		$comments->field('kind', 'string');
		$comments->field('subjectId', 'int')->column('subject_id');
		if ($dynamic) {
			$comments->relation('subject', RuntimeSubject::class)->discriminator('kind')->innerKey('subjectId')
				->metadata('query.loader', MorphToLoader::class);
		} else {
			$comments->relation('subject', MorphToRelation::class)->discriminator('kind')->innerKey('subjectId')
				->targets(['post' => 'posts', 'video' => 'videos']);
		}
		$posts = $defs->collection('posts')->primaryKey('id');
		$posts->field('id', 'int')->column('post_key')->hidden(true);
		$posts->field('title', 'string');
		$videos = $defs->collection('videos')->primaryKey('videoId');
		$videos->field('videoId', 'int')->column('video_key')->hidden(true);
		$videos->field('duration', 'int');
		if ($deep) {
			$videos->policy(AllowAllPolicy::class);
			foreach ([$posts, $videos] as $target) {
				$target->field('authorId', 'int')->column('author_id');
				$target->belongsTo('author', 'authors')->innerKey('authorId')->outerKey('id');
			}
			$authors = $defs->collection('authors')->primaryKey('id')->policy(AllowAllPolicy::class);
			$authors->field('id', 'int');
			$authors->belongsTo('company', 'companies')->innerKey('id')->outerKey('id');
			$companies = $defs->collection('companies')->primaryKey('id')->policy(AllowAllPolicy::class);
			$companies->field('id', 'int');
			$companies->belongsTo('country', 'countries')->innerKey('id')->outerKey('id');
			$countries = $defs->collection('countries')->primaryKey('id')->policy(CountryReadPolicy::class);
			$countries->field('id', 'int');
			$countries->field('name', 'string');
		}
		if ($policies) {
			$comments->policy(AllowAllPolicy::class);
			$posts->policy(SubjectReadPolicy::class);
			$posts->field('secret', 'string');
		}
		$registry = Registry::fromArray($defs->build()->toArray());
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE comments (id INTEGER PRIMARY KEY, kind TEXT, subject_id INTEGER)');
		$db->sql('CREATE TABLE posts (post_key INTEGER PRIMARY KEY, title TEXT)');
		$db->sql('CREATE TABLE videos (video_key INTEGER PRIMARY KEY, duration INTEGER)');
		$db->sql("INSERT INTO posts VALUES (10, 'Post 10'), (11, 'Post 11')");
		if ($policies) {
			$db->sql("ALTER TABLE posts ADD COLUMN secret TEXT DEFAULT 'private'");
		}
		$db->sql('INSERT INTO videos VALUES (10, 60)');
		if ($deep) {
			$db->sql('ALTER TABLE posts ADD COLUMN author_id INTEGER DEFAULT 1');
			$db->sql('ALTER TABLE videos ADD COLUMN author_id INTEGER DEFAULT 2');
			$db->sql('CREATE TABLE authors (id INTEGER PRIMARY KEY)');
			$db->sql('CREATE TABLE companies (id INTEGER PRIMARY KEY)');
			$db->sql('CREATE TABLE countries (id INTEGER PRIMARY KEY, name TEXT)');
			$db->sql('INSERT INTO authors VALUES (1), (2)');
			$db->sql('INSERT INTO companies VALUES (1), (2)');
			$db->sql("INSERT INTO countries VALUES (1, 'BR'), (2, 'PT')");
		}
		for ($i = 1; $i <= $count; ++$i) {
			$type = $i % 3 === 0 ? 'video' : 'post';
			$key = $i % 3 === 2 ? 11 : 10;
			$db->sql("INSERT INTO comments VALUES ($i, '$type', $key)");
		}
		$executor = $this->recordingExecutor($db);
		$scope = new Scope('visible', static fn ($source) => $source->field('id')->eq(10));
		$set = (new ScopeSet())->with($registry->getCollection('posts'), $scope);
		$query = new SelectQuery($registry->getCollection('comments'), $executor, scopeContext: $scoped ? ScopeContext::fromSet($set) : null);
		$query->select($query->id, $query->subject)->orderBy($query->id->desc());

		return [$query, $executor, $db];
	}

	private function recordingExecutor(Database $db): QueryExecutorInterface
	{
		return new class (new SelectExecutor($db)) implements QueryExecutorInterface {
			public array $queries = [];

			public function __construct(private QueryExecutorInterface $inner)
			{
			}

			public function fetchAll(SelectQuery $query): array
			{
				$this->queries[] = $query->getCollection()->getName();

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
	}
}

final class RoutedSubject extends RelationDefinition implements RelationSchemaResolverInterface
{
	use ResolvesRelationSchema;

	public function getResolverFields(): array
	{
		return ['kind', 'lookup'];
	}

	protected function createSchema(array $sourceValues): RelationSchema
	{
		$collection = match ($sourceValues['kind']) {
			'post', 'article' => 'posts',
			'video' => 'videos',
		};

		return new RelationSchema(
			$this->requireCollectionParent(static::class),
			$this->collectionLookup()->getCollection($collection),
			RelationKeyPairing::from($this->getInnerKeys(), [match ($sourceValues['lookup']) {
				'id' => 'id',
				'code' => 'code',
			}]),
			RelationCardinality::SINGLE,
			ReferenceSide::SOURCE,
		);
	}
}

final class RuntimeSubject extends MorphToRelation
{
	public static array $resolved = [];

	protected function targetName(int|string $type): ?string
	{
		self::$resolved[] = $type;

		return match ($type) {
			'post' => 'posts',
			'video' => 'videos',
			default => null,
		};
	}
}

final class SubjectReadPolicy extends AbstractPolicy
{
	public function get(OperationContext $context): bool
	{
		return $context->user === 'reader' && $context->relation === 'subject' && $context->parent?->collection->getName() === 'comments';
	}

	public function readableFields(OperationContext $context): array
	{
		return ['title', 'author'];
	}

	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		return new Scope('permitted', static fn ($source) => $source->field('id')->eq(10));
	}
}

final class CountryReadPolicy extends AbstractPolicy
{
	public function get(OperationContext $context): bool
	{
		return $context->parent?->collection->getName() === 'companies';
	}

	public function readableFields(OperationContext $context): array
	{
		return ['name'];
	}
}
