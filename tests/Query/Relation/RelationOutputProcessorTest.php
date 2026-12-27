<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query\Relation;

use ON\Data\Database\Query\SelectExecutor;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\MorphToRelation;
use ON\Data\Mapper\Attribute\MapCollection;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\Result\FetchedRow;
use ON\Data\Query\Result\WritableResultHandler;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\RecordRead;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\ObjectSelection;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationSchema;
use ON\Database\Database;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use WeakMap;
use WeakReference;

#[RequiresPhpExtension('pdo_sqlite')]
final class RelationOutputProcessorTest extends TestCase
{
	private PDO $pdo;
	private Registry $registry;
	private QueryExecutorInterface $executor;

	protected function setUp(): void
	{
		$this->pdo = new PDO('sqlite::memory:');
		$this->pdo->exec(<<<'SQL'
			CREATE TABLE companies (id INTEGER PRIMARY KEY, name TEXT);
			CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, company_id INTEGER);
			CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT, author_id INTEGER, reviewer_id INTEGER);
			CREATE TABLE comments (id INTEGER PRIMARY KEY, body TEXT, target_type TEXT, target_id INTEGER, author_id INTEGER);
			INSERT INTO companies VALUES (100, 'Acme');
			INSERT INTO users VALUES (1, 'Ada', 100), (2, 'Bia', NULL);
			INSERT INTO posts VALUES (10, 'First', 1, 2), (20, 'Second', 1, 2);
			INSERT INTO comments VALUES (1000, 'Nice', 'post', 10, 1);
			SQL);
		$this->executor = new SelectExecutor(Database::fromPdo($this->pdo));

		$defs = new Definitions();
		$companies = $defs->collection('companies')->table('companies')->primaryKey('id');
		$companies->field('id', 'int');
		$companies->field('name', 'string');

		$users = $defs->collection('users')->table('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->field('companyId', 'int')->column('company_id')->nullable(true);
		$users->belongsTo('company', 'companies')->innerKey('companyId')->outerKey('id')->nullable(true);
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('authorId');

		$posts = $defs->collection('posts')->table('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('title', 'string');
		$posts->field('authorId', 'int')->column('author_id');
		$posts->field('reviewerId', 'int')->column('reviewer_id')->nullable(true);
		$posts->belongsTo('reviewer', 'users')->innerKey('reviewerId')->outerKey('id')->nullable(true);

		$comments = $defs->collection('comments')->table('comments')->primaryKey('id');
		$comments->field('id', 'int');
		$comments->field('body', 'string');
		$comments->field('targetType', 'string')->column('target_type');
		$comments->field('targetId', 'int')->column('target_id');
		$comments->field('authorId', 'int')->column('author_id');
		$comments->relation('target', MorphToRelation::class)->discriminator('targetType')->innerKey('targetId')->targets(['post' => 'posts']);
		$comments->belongsTo('author', 'users')->innerKey('authorId')->outerKey('id');

		$this->registry = $defs->build();
	}

	public function testDetachedManagedAndExternalModesShareOutputSourcesAndCoverageSemantics(): void
	{
		$build = function (): SelectQuery {
			$query = $this->query('users');
			$query->select(
				$query->name->as('displayName'),
				$query->name->upper()->as('upperName'),
				$query->company->name->as('companyName'),
			)->orderBy($query->id->asc());
			$query->posts
				->select('title')
				->where($query->posts->id->gte(10))
				->orderBy($query->posts->id->asc());
			$query->posts->reviewer->select('name');

			return $query;
		};

		// 1. Detached read-only
		$detached = $build()->fetchAll();
		$expected = [
			[
				'displayName' => 'Ada',
				'upperName' => 'ADA',
				'companyName' => 'Acme',
				'posts' => [
					['title' => 'First', 'reviewer' => ['name' => 'Bia']],
					['title' => 'Second', 'reviewer' => ['name' => 'Bia']],
				],
			],
			[
				'displayName' => 'Bia',
				'upperName' => 'BIA',
				'companyName' => null,
				'posts' => [],
			],
		];
		self::assertSame($expected, $detached);

		// 2. Managed store-backed (attach() without FetchedRow)
		$store = new RecordStore();
		$managedHandler = new class ($store) implements WritableResultHandler {
			public int $attachCalls = 0;
			public int $trackCalls = 0;

			/** @var list<array{displayName: mixed, upperName: mixed, companyName: mixed, coverage: RelationLoadKnowledge}> */
			public array $inspected = [];

			/** @var list<WeakReference<object>> */
			public array $contexts = [];

			public function __construct(private readonly RecordStore $store)
			{
			}

			public function records(): ?RecordStore
			{
				return $this->store;
			}

			public function prepare(SelectQuery $query): RepresentationSchema
			{
				return $query->projection();
			}

			public function track(SelectQuery $query, RepresentationSchema $schema, array $rows, array $observations): void
			{
				++$this->trackCalls;
			}

			public function attach(RepresentationSchema $schema, array $objects, WeakMap $bindings): void
			{
				++$this->attachCalls;
				foreach ($objects as $object) {
					[$record, $ctx] = $bindings[$object];
					$this->contexts[] = WeakReference::create($ctx);
					$entry = $record->context($ctx);
					$this->inspected[] = [
						'displayName' => $record->get('displayName', $ctx),
						'upperName' => $record->get('upperName', $ctx),
						'companyName' => $record->get('companyName', $ctx),
						'coverage' => $entry['relations']['posts']['coverage'],
					];
				}
			}
		};
		$managedObjects = $build()->to(stdClass::class)->writable($managedHandler)->fetchAll();
		self::assertSame(1, $managedHandler->attachCalls);
		self::assertSame(0, $managedHandler->trackCalls);
		self::assertSame($expected, $this->normalizeObjects($managedObjects));
		self::assertSame([
			['displayName' => 'Ada', 'upperName' => 'ADA', 'companyName' => 'Acme', 'coverage' => RelationLoadKnowledge::Partial],
			['displayName' => 'Bia', 'upperName' => 'BIA', 'companyName' => null, 'coverage' => RelationLoadKnowledge::Partial],
		], $managedHandler->inspected);
		gc_collect_cycles();
		foreach ($managedHandler->contexts as $contextRef) {
			self::assertNull($contextRef->get());
		}

		// 3. External non-store (track() with logical FetchedRow export)
		$externalHandler = new class () implements WritableResultHandler {
			/** @var list<FetchedRow> */
			public array $rows = [];

			public function records(): ?RecordStore
			{
				return null;
			}

			public function prepare(SelectQuery $query): RepresentationSchema
			{
				return $query->projection();
			}

			public function track(SelectQuery $query, RepresentationSchema $schema, array $rows, array $observations): void
			{
				$this->rows = $rows;
			}

			public function attach(RepresentationSchema $schema, array $objects, WeakMap $bindings): void
			{
				TestCase::fail('External handler must not receive attach().');
			}
		};
		$externalObjects = $build()->to(stdClass::class)->writable($externalHandler)->fetchAll();
		self::assertSame($expected, $this->normalizeObjects($externalObjects));
		self::assertCount(2, $externalHandler->rows);

		// Logical source fields and schema binding order are preserved.
		self::assertSame([
			'' => ['name' => 'Ada', 'id' => 1],
			'company' => ['name' => 'Acme', 'id' => 100],
		], $externalHandler->rows[0]->sources);
		self::assertSame(['upperName' => 'ADA'], $externalHandler->rows[0]->computed);
		self::assertSame(RelationLoadKnowledge::Partial, $externalHandler->rows[0]->coverage['posts']);
		self::assertSame($externalObjects[0], $externalHandler->rows[0]->object);

		// Optional null flat source projects null fields cleanly and preserves Partial coverage on empty owner.
		self::assertSame([
			'' => ['name' => 'Bia', 'id' => 2],
			'company' => ['name' => null, 'id' => null],
		], $externalHandler->rows[1]->sources);
		self::assertSame(RelationLoadKnowledge::Partial, $externalHandler->rows[1]->coverage['posts']);
		self::assertSame([], $externalHandler->rows[1]->relations['posts']);

		// Shared child record (reviewer Bia) receives distinct FetchedRow instances bound to each mapped DTO.
		$post0 = $externalHandler->rows[0]->relations['posts'][0];
		$post1 = $externalHandler->rows[0]->relations['posts'][1];
		self::assertSame(['' => ['title' => 'First', 'id' => 10]], $post0->sources);
		self::assertSame(['' => ['title' => 'Second', 'id' => 20]], $post1->sources);
		self::assertNotSame($post0->relations['reviewer'], $post1->relations['reviewer']);
		self::assertSame(['' => ['name' => 'Bia', 'id' => 2]], $post0->relations['reviewer']->sources);
		self::assertSame($externalObjects[0]->posts[0]->reviewer, $post0->relations['reviewer']->object);
		self::assertSame($externalObjects[0]->posts[1]->reviewer, $post1->relations['reviewer']->object);
	}

	public function testSparseOmittedColumnsStayDistinctFromExplicitNullAcrossModes(): void
	{
		$executor = new class () implements QueryExecutorInterface {
			public function fetchAll(SelectQuery $query): array
			{
				// Row 1 omits companyName completely (sparse); Row 2 supplies explicit null.
				// Projection order: c0 = name, c1 = company.name, c2 = id (implicit), c3 = company.id (implicit).
				return [
					['c0' => 'Ada', 'c2' => 1],
					['c0' => 'Bia', 'c1' => null, 'c2' => 2, 'c3' => null],
				];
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

		// Add an ObjectSelection so needsRowAssemble() is true in detached mode too (root has no child branches -> extractRow()).
		$build = function () use ($executor): SelectQuery {
			$query = new SelectQuery($this->collection('users'), $executor);
			$query->select(
				$query->name,
				$query->company->name->as('companyName'),
				new ObjectSelection('meta'),
			);

			return $query;
		};

		// Detached
		$detached = $build()->fetchAll();
		self::assertSame([
			['name' => 'Ada', 'meta' => []],
			['name' => 'Bia', 'companyName' => null, 'meta' => []],
		], $detached);

		// Managed
		$store = new RecordStore();
		$managedQuery = $build();
		$managedRuntime = new LoadRuntime($managedQuery, $executor, $managedQuery->projection(), includeIdentity: true, read: new RecordRead($store, $this->registry));
		$roots = [];
		$managedRows = iterator_to_array($managedRuntime->fetchBound(false, $roots), false);
		self::assertSame($detached, $managedRows);
		self::assertFalse($roots[0][0]->has('companyName', $roots[0][1]));
		self::assertTrue($roots[1][0]->has('companyName', $roots[1][1]));
		self::assertNull($roots[1][0]->get('companyName', $roots[1][1]));
		$managedRuntime->releaseSelections();

		// External FetchedRow
		$query = $build();
		$runtime = new LoadRuntime($query, $executor, $query->projection(), includeIdentity: true);
		$fetched = [];
		$rows = iterator_to_array($runtime->fetchRows(false, $fetched), false);
		self::assertSame($detached, $rows);
		self::assertSame(['' => ['name' => 'Ada', 'id' => 1]], $fetched[0]->sources);
		self::assertSame(['' => ['name' => 'Bia', 'id' => 2], 'company' => ['name' => null, 'id' => null]], $fetched[1]->sources);
	}

	public function testComputedNodeEvaluatesPerAppearanceAcrossDetachedManagedAndExternalModes(): void
	{
		$makeCounter = static fn (): ComputedNode => new class () implements ComputedNode {
			private int $calls = 0;

			public function inputs(): array
			{
				return ['name'];
			}

			public function getPath(): string
			{
				return 'tag';
			}

			public function evaluate(array $values): string
			{
				return $values['name'] . '#' . (++$this->calls);
			}
		};

		$build = function () use ($makeCounter): SelectQuery {
			$query = $this->query('users');
			$query->select('id')->where($query->id->eq(1));
			$query->posts->select('id')->orderBy($query->posts->id->asc());
			$query->posts->reviewer->select($makeCounter());

			return $query;
		};

		// Detached
		$detached = $build()->fetchOne();
		self::assertSame(['Bia#1', 'Bia#2'], array_column(array_column($detached['posts'], 'reviewer'), 'tag'));

		// Managed
		$store = new RecordStore();
		$managedQuery = $build();
		$runtime = new LoadRuntime($managedQuery, $this->executor, $managedQuery->projection(), includeIdentity: true, read: new RecordRead($store, $this->registry));
		$roots = [];
		$managedRows = iterator_to_array($runtime->fetchBound(true, $roots), false);
		self::assertSame(['Bia#1', 'Bia#2'], array_column(array_column($managedRows[0]['posts'], 'reviewer'), 'tag'));
		$runtime->releaseSelections();

		// External FetchedRow
		$externalQuery = $build();
		$externalRuntime = new LoadRuntime($externalQuery, $this->executor, $externalQuery->projection(), includeIdentity: true);
		$fetched = [];
		$externalRows = iterator_to_array($externalRuntime->fetchRows(true, $fetched), false);
		self::assertSame(['Bia#1', 'Bia#2'], array_column(array_column($externalRows[0]['posts'], 'reviewer'), 'tag'));
		self::assertSame(['tag' => 'Bia#1'], $fetched[0]->relations['posts'][0]->relations['reviewer']->computed);
		self::assertSame(['tag' => 'Bia#2'], $fetched[0]->relations['posts'][1]->relations['reviewer']->computed);
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testRepeatedIdentityKeepsEachRowsSparseSelection(bool $assemble): void
	{
		$executor = new class ($assemble) implements QueryExecutorInterface {
			public function __construct(private readonly bool $assemble)
			{
			}

			public function fetchAll(SelectQuery $query): array
			{
				return $this->assemble
					? [['c0' => 1, 'c1' => null], ['c0' => 1]]
					: [['id' => 1, 'name' => null], ['id' => 1]];
			}

			public function fetchOne(SelectQuery $query): ?array
			{
				return null;
			}

			public function iterate(SelectQuery $query): iterable
			{
				return $this->fetchAll($query);
			}
		};
		$query = new SelectQuery($this->collection('users'), $executor);
		$query->select('id', 'name');
		if ($assemble) {
			$query->select(new ObjectSelection('meta'));
		}
		$schema = $query->projection();
		$runtime = new LoadRuntime($query->copy(), $executor, $schema, includeIdentity: true, read: new RecordRead());
		$roots = [];
		$rows = iterator_to_array($runtime->fetchBound(false, $roots), false);
		$extra = $assemble ? ['meta' => []] : [];
		self::assertSame([['id' => 1, 'name' => null] + $extra, ['id' => 1] + $extra], $rows);
		self::assertSame($roots[0][0], $roots[1][0]);
		self::assertTrue($roots[0][0]->has('name', $roots[0][1]));
		self::assertFalse($roots[1][0]->has('name', $roots[1][1]));
		$runtime->releaseSelections();

		$external = new LoadRuntime($query, $executor, $schema, includeIdentity: true);
		$fetched = [];
		$output = $external->fetchRows(false, $fetched);
		self::assertSame($rows, is_array($output) ? $output : iterator_to_array($output, false));
		self::assertSame(['' => ['id' => 1]], $fetched[1]->sources);
		$read = new RecordRead();
		$first = $fetched[0]->resolve($read, $schema);
		$second = $fetched[1]->resolve($read, $schema);
		self::assertArrayHasKey('name', $first->fieldBindings);
		self::assertArrayNotHasKey('name', $second->fieldBindings);
	}

	public function testRepeatedFlatJoinRawRowsKeepIndependentBoundContexts(): void
	{
		// Case 1: Flat bindFlat() path (explicit root PK, no assembly)
		$flatQuery = $this->query('users');
		$join = $flatQuery->join($this->collection('posts'));
		$join->on($flatQuery->id->eq($join->field('authorId')));
		$flatQuery->select($flatQuery->id, $join->field('title')->upper()->as('postTitle'))
			->where($flatQuery->id->eq(1))
			->orderBy($join->field('id')->asc());

		$store = new RecordStore();
		$runtime = new LoadRuntime($flatQuery, $this->executor, $flatQuery->projection(), includeIdentity: true, read: new RecordRead($store, $this->registry));
		$roots = [];
		$rows = iterator_to_array($runtime->fetchBound(false, $roots), false);

		self::assertSame([
			['id' => 1, 'postTitle' => 'FIRST'],
			['id' => 1, 'postTitle' => 'SECOND'],
		], $rows);
		self::assertCount(2, $roots);
		self::assertSame($roots[0][0], $roots[1][0]);
		self::assertNotSame($roots[0][1], $roots[1][1]);
		self::assertSame('FIRST', $roots[0][0]->get('postTitle', $roots[0][1]));
		self::assertSame('SECOND', $roots[1][0]->get('postTitle', $roots[1][1]));
		$runtime->releaseSelections();

		// Case 2: Assembled processRoot() raw-rows path (implicit PK triggers row assembly without children)
		$assembledQuery = $this->query('users');
		$join2 = $assembledQuery->join($this->collection('posts'));
		$join2->on($assembledQuery->id->eq($join2->field('authorId')));
		$assembledQuery->select($assembledQuery->name, $join2->field('title')->upper()->as('postTitle'))
			->where($assembledQuery->id->eq(1))
			->orderBy($join2->field('id')->asc());

		$assembledStore = new RecordStore();
		$assembledHandler = new class ($assembledStore) implements WritableResultHandler {
			/** @var list<string> */
			public array $titles = [];

			public function __construct(private readonly RecordStore $store)
			{
			}

			public function records(): ?RecordStore
			{
				return $this->store;
			}

			public function prepare(SelectQuery $query): RepresentationSchema
			{
				return $query->projection();
			}

			public function track(SelectQuery $query, RepresentationSchema $schema, array $rows, array $observations): void
			{
			}

			public function attach(RepresentationSchema $schema, array $objects, WeakMap $bindings): void
			{
				foreach ($objects as $object) {
					[$record, $ctx] = $bindings[$object];
					$this->titles[] = $record->get('postTitle', $ctx);
				}
			}
		};
		$assembledObjects = $assembledQuery->to(stdClass::class)->writable($assembledHandler)->fetchAll();
		self::assertSame([
			['name' => 'Ada', 'postTitle' => 'FIRST'],
			['name' => 'Ada', 'postTitle' => 'SECOND'],
		], $this->normalizeObjects($assembledObjects));
		self::assertSame(['FIRST', 'SECOND'], $assembledHandler->titles);
	}

	public function testHiddenPromotionRejectsCollisionWithObjectNode(): void
	{
		$query = $this->query('users');
		$query->select($query->id, new ObjectSelection('reviewer', label: 'name'));
		$query->posts->hidden()->reviewer->select('name');

		$this->expectException(RelationSelectionException::class);
		$query->fetchAll();
	}

	public function testDeferredRelationBeforeRegularRelationPreservesPublicKeyOrder(): void
	{
		$query = $this->query('comments');
		$query->select('id');
		$query->target->select('title');
		$query->author->select('name');

		$rows = $query->fetchAll();
		self::assertCount(1, $rows);
		self::assertSame(['id', 'target', 'author'], array_keys($rows[0]));
		self::assertSame(['title' => 'First'], $rows[0]['target']);
		self::assertSame(['name' => 'Ada'], $rows[0]['author']);
	}

	public function testMidStreamFailureReleasesBoundExecutionContexts(): void
	{
		$store = new RecordStore();
		$query = $this->query('users');
		$query->select('id', new class () implements ComputedNode {
			private int $calls = 0;

			public function inputs(): array
			{
				return ['name'];
			}

			public function getPath(): string
			{
				return 'boom';
			}

			public function evaluate(array $values): string
			{
				if (++$this->calls === 2) {
					throw new RuntimeException('boom on row 2');
				}

				return $values['name'];
			}
		})->orderBy($query->id->asc());

		$runtime = new LoadRuntime($query, $this->executor, $query->projection(), includeIdentity: true, read: new RecordRead($store, $this->registry));
		$roots = [];
		$ctxRef = null;

		try {
			foreach ($runtime->fetchBound(false, $roots) as $index => $row) {
				if ($index === 0) {
					$ctxRef = WeakReference::create($roots[0][1]);
				}
			}
			self::fail('Expected mid-stream exception.');
		} catch (RuntimeException $error) {
			self::assertSame('boom on row 2', $error->getMessage());
			unset($error);
		}

		unset($roots);
		gc_collect_cycles();
		self::assertNotNull($ctxRef);
		self::assertNull($ctxRef->get());
	}

	public function testPlainScalarReadOnlyFastPathSkipsSchemaCompilation(): void
	{
		$query = $this->query('users');
		$query->select('id', 'name')->orderBy($query->id->asc());
		$rows = $query->fetchAll();

		self::assertSame([
			['id' => 1, 'name' => 'Ada'],
			['id' => 2, 'name' => 'Bia'],
		], $rows);
		self::assertNull($query->getFetchSchema());
	}

	public function testConstructorReorderingPreservesPerItemBindingsInManagedAndExternalModes(): void
	{
		$build = function (): SelectQuery {
			$query = $this->query('users');
			$query->select('id')->where($query->id->eq(1));
			$query->posts->select('title')->orderBy($query->posts->id->asc());

			return $query;
		};

		// Managed store-backed: constructor reverses posts, bindings still match each post DTO to its own Record.
		$store = new RecordStore();
		$managedTitles = [];
		$managedHandler = new class ($store, $managedTitles) implements WritableResultHandler {
			/** @param list<string> $titles */
			public function __construct(private readonly RecordStore $store, public array &$titles)
			{
			}

			public function records(): ?RecordStore
			{
				return $this->store;
			}

			public function prepare(SelectQuery $query): RepresentationSchema
			{
				return $query->projection();
			}

			public function track(SelectQuery $query, RepresentationSchema $schema, array $rows, array $observations): void
			{
				TestCase::fail('Managed handler must not call track().');
			}

			public function attach(RepresentationSchema $schema, array $objects, WeakMap $bindings): void
			{
				foreach ($objects[0]->posts as $postDto) {
					[$record, $ctx] = $bindings[$postDto];
					$this->titles[] = $record->get('title', $ctx);
				}
			}
		};
		$managed = $build()->to(ReorderingAuthorDto::class)->writable($managedHandler)->fetchOne();
		self::assertInstanceOf(ReorderingAuthorDto::class, $managed);
		self::assertSame(['Second', 'First'], array_column($managed->posts, 'title'));
		self::assertSame(['Second', 'First'], $managedTitles);

		// External FetchedRow: childrenFor() matches the reversed DTO order back to exact FetchedRows.
		$externalTitles = [];
		$externalHandler = new class ($externalTitles) implements WritableResultHandler {
			/** @param list<string> $titles */
			public function __construct(public array &$titles)
			{
			}

			public function records(): ?RecordStore
			{
				return null;
			}

			public function prepare(SelectQuery $query): RepresentationSchema
			{
				return $query->projection();
			}

			public function track(SelectQuery $query, RepresentationSchema $schema, array $rows, array $observations): void
			{
				$ordered = $rows[0]->childrenFor('posts', $rows[0]->object->posts);
				foreach ($ordered as $childRow) {
					$this->titles[] = $childRow->sources['']['title'];
				}
			}

			public function attach(RepresentationSchema $schema, array $objects, WeakMap $bindings): void
			{
				TestCase::fail('External handler must not call attach().');
			}
		};
		$external = $build()->to(ReorderingAuthorDto::class)->writable($externalHandler)->fetchOne();
		self::assertInstanceOf(ReorderingAuthorDto::class, $external);
		self::assertSame(['Second', 'First'], array_column($external->posts, 'title'));
		self::assertSame(['Second', 'First'], $externalTitles);
	}

	private function collection(string $name): CollectionInterface
	{
		return $this->registry->getCollection($name);
	}

	private function query(string $collection): SelectQuery
	{
		return new SelectQuery($this->collection($collection), $this->executor);
	}

	/**
	 * @param list<object> $objects
	 * @return list<array<string, mixed>>
	 */
	private function normalizeObjects(array $objects): array
	{
		return array_map(fn (object $object): array => $this->normalizeObject($object), $objects);
	}

	/** @return array<string, mixed> */
	private function normalizeObject(object $object): array
	{
		$result = [];
		foreach (get_object_vars($object) as $key => $value) {
			if ($value instanceof stdClass) {
				$result[$key] = $this->normalizeObject($value);
			} elseif (is_array($value)) {
				$result[$key] = array_map(
					fn (mixed $item): mixed => $item instanceof stdClass ? $this->normalizeObject($item) : $item,
					$value,
				);
			} else {
				$result[$key] = $value;
			}
		}

		return $result;
	}
}

final class ReorderingPostDto
{
	public function __construct(public string $title)
	{
	}
}

final class ReorderingAuthorDto
{
	/** @param list<ReorderingPostDto> $posts */
	public function __construct(
		public int $id,
		#[MapCollection(ReorderingPostDto::class)]
		public array $posts = [],
	) {
		$this->posts = array_reverse($this->posts);
	}
}
