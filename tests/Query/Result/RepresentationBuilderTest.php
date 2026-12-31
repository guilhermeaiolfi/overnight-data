<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query\Result;

use ON\Data\Database\Query\SelectExecutor;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\MorphToRelation;
use ON\Data\Mapper\Attribute\MapCollection;
use function ON\Data\Mapper\map;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\Result\RecordRepresentation;
use ON\Data\Query\Result\RepresentationBuilder;
use ON\Data\Query\Result\WritableQuerySessionInterface;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\Computed;
use ON\Data\Schema\ObjectSelection;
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
final class RepresentationBuilderTest extends TestCase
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

	public function testDetachedAndManagedModesShareOutputSourcesAndCoverageSemantics(): void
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

		$managedHandler = new class () implements WritableQuerySessionInterface {
			public int $trackCalls = 0;

			/** @var list<array{displayName: mixed, upperName: mixed, companyName: mixed, coverage: RelationCoverage}> */
			public array $inspected = [];

			/** @var list<WeakReference<object>> */
			public array $contexts = [];

			public function assertWritable(RepresentationSchema $schema): void
			{
			}

			public function track(WeakMap $bindings): void
			{
				++$this->trackCalls;
				$this->contexts[] = WeakReference::create($bindings);
				foreach ($bindings as $object => $representation) {
					if (! $representation->getSchema()->hasRelation('posts')) {
						continue;
					}
					$values = $representation->getValues();
					$this->inspected[] = [
						'displayName' => $values['displayName'],
						'upperName' => $values['upperName'],
						'companyName' => $values['companyName'],
						'coverage' => $representation->getRelation('posts')->getCoverage(),
					];
				}
			}
		};
		$managedObjects = $build()->to(stdClass::class)->writable($managedHandler)->fetchAll();
		self::assertSame(1, $managedHandler->trackCalls);
		self::assertSame($expected, $this->normalizeObjects($managedObjects));
		self::assertSame([
			['displayName' => 'Ada', 'upperName' => 'ADA', 'companyName' => 'Acme', 'coverage' => RelationCoverage::Partial],
			['displayName' => 'Bia', 'upperName' => 'BIA', 'companyName' => null, 'coverage' => RelationCoverage::Partial],
		], $managedHandler->inspected);
		gc_collect_cycles();
		foreach ($managedHandler->contexts as $contextRef) {
			self::assertNull($contextRef->get());
		}
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testFlatFieldsAndExpressionsStayIndependentOfNestedFilters(bool $separate): void
	{
		$query = $this->query('users');
		$query->select('id', $query->company->name->as('companyName'), $query->company->name->lower()->as('lowerName'));
		$flat = ['id' => 1, 'companyName' => 'Acme', 'lowerName' => 'acme'];
		self::assertSame($flat, $query->fetchOne(1));

		$company = $query->company->select('id');
		if ($separate) {
			$company->separate();
		}
		self::assertSame($flat + ['company' => ['id' => 100]], $query->fetchOne(1));
		$company->where($company->id->eq(100));
		self::assertSame($flat + ['company' => ['id' => 100]], $query->fetchOne(1));
		$company->where($company->name->eq('Other'));
		self::assertSame($flat + ['company' => null], $query->fetchOne(1));
		self::assertSame(['id' => 2, 'companyName' => null, 'lowerName' => null, 'company' => null], $query->fetchOne(2));
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testFlatSourceCannotReuseAPathWithAnyFilteredStep(bool $filterAuthor): void
	{
		$query = $this->query('comments');
		$query->select($query->author->company->name->as('companyName'));
		$author = $query->author->select('id');
		$company = $author->company->select('id');
		$filtered = $filterAuthor ? $author : $company;
		$filtered->where($filtered->id->eq(999));

		self::assertSame([
			'companyName' => 'Acme',
			'author' => $filterAuthor ? null : ['id' => 1, 'company' => null],
		], $query->fetchOne(1000));
	}

	public function testFilteredCompanyAndItsUnfilteredAliasHaveIndependentMembership(): void
	{
		$query = $this->query('users');
		$query->select($query->company->name->as('companyName'));
		$query->company->select('id')->where($query->company->id->eq(999));
		$query->relation('company', as: 'employer')->select('id');

		self::assertSame(['companyName' => 'Acme', 'company' => null, 'employer' => ['id' => 100]], $query->fetchOne(1));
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
		$managedQuery = $build();
		$managedRuntime = new LoadRuntime($managedQuery, $executor, $managedQuery->getRepresentationSchema(), managed: true);
		$roots = [];
		$managedRows = iterator_to_array($managedRuntime->fetchRows(false, $roots), false);
		self::assertSame($detached, $managedRows);
		/** @var WeakMap<object, RecordRepresentation> $bindings */
		$bindings = new WeakMap();
		[$first, $second] = map($managedRows)->collection()->to(stdClass::class, RepresentationBuilder::bindMapped($roots, $bindings));
		self::assertArrayNotHasKey('companyName', $bindings[$first]->getValues());
		self::assertArrayHasKey('companyName', $bindings[$second]->getValues());
		self::assertNull($bindings[$second]->getValues()['companyName']);
		$managedRuntime->releaseSelections();
	}

	public function testComputedNodeEvaluatesPerAppearanceAcrossDetachedAndManagedModes(): void
	{
		$makeCounter = static function (): Computed {
			$counter = (object) ['calls' => 0];

			return new readonly class ($counter) extends Computed {
				public function __construct(private stdClass $counter)
				{
				}

				public function name(): string
				{
					return 'tag';
				}

				public function inputs(): array
				{
					return ['name'];
				}

				public function get(array $values): string
				{
					return $values['name'] . '#' . (++$this->counter->calls);
				}
			};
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
		$managedQuery = $build();
		$runtime = new LoadRuntime($managedQuery, $this->executor, $managedQuery->getRepresentationSchema(), managed: true);
		$managedRows = iterator_to_array($runtime->fetchRows(true), false);
		self::assertSame(['Bia#1', 'Bia#2'], array_column(array_column($managedRows[0]['posts'], 'reviewer'), 'tag'));
		$runtime->releaseSelections();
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
					? [['c0' => 1, 'c1' => 'Ada'], ['c0' => 1], ['c0' => 1, 'c1' => null]]
					: [['id' => 1, 'name' => 'Ada'], ['id' => 1], ['id' => 1, 'name' => null]];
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
		$schema = $query->getRepresentationSchema();
		$runtime = new LoadRuntime($query->copy(), $executor, $schema, managed: true);
		$roots = [];
		$rows = iterator_to_array($runtime->fetchRows(false, $roots), false);
		$extra = $assemble ? ['meta' => []] : [];
		self::assertSame([
			['id' => 1, 'name' => 'Ada'] + $extra,
			['id' => 1] + $extra,
			['id' => 1, 'name' => null] + $extra,
		], $rows);
		/** @var WeakMap<object, RecordRepresentation> $bindings */
		$bindings = new WeakMap();
		[$first, $second, $third] = map($rows)->collection()->to(stdClass::class, RepresentationBuilder::bindMapped($roots, $bindings));
		$original = $bindings[$first]->getRootRecord();
		$updated = $bindings[$third]->getRootRecord();
		self::assertSame($original->getIdentity(), $updated->getIdentity());
		self::assertSame('Ada', $original->get('name'));
		self::assertNull($updated->get('name'));
		self::assertSame($original, $bindings[$second]->getRootRecord());
		self::assertArrayHasKey('name', $bindings[$first]->getValues());
		self::assertArrayNotHasKey('name', $bindings[$second]->getValues());
		$runtime->releaseSelections();
	}

	public function testRepeatedFlatJoinRawRowsKeepIndependentBoundContexts(): void
	{
		// Case 1: Flat buildFlat() path (explicit root PK, no assembly)
		$flatQuery = $this->query('users');
		$join = $flatQuery->join($this->collection('posts'));
		$join->on($flatQuery->id->eq($join->field('authorId')));
		$flatQuery->select($flatQuery->id, $join->field('title')->upper()->as('postTitle'))
			->where($flatQuery->id->eq(1))
			->orderBy($join->field('id')->asc());

		$runtime = new LoadRuntime($flatQuery, $this->executor, $flatQuery->getRepresentationSchema(), managed: true);
		$roots = [];
		$rows = iterator_to_array($runtime->fetchRows(false, $roots), false);

		self::assertSame([
			['id' => 1, 'postTitle' => 'FIRST'],
			['id' => 1, 'postTitle' => 'SECOND'],
		], $rows);
		/** @var WeakMap<object, RecordRepresentation> $bindings */
		$bindings = new WeakMap();
		[$first, $second] = map($rows)->collection()->to(stdClass::class, RepresentationBuilder::bindMapped($roots, $bindings));
		self::assertSame($bindings[$first]->getRootRecord(), $bindings[$second]->getRootRecord());
		self::assertSame('FIRST', $bindings[$first]->getValues()['postTitle']);
		self::assertSame('SECOND', $bindings[$second]->getValues()['postTitle']);
		$runtime->releaseSelections();

		// Case 2: Assembled buildBranch() raw-rows path (implicit PK triggers row assembly without children)
		$assembledQuery = $this->query('users');
		$join2 = $assembledQuery->join($this->collection('posts'));
		$join2->on($assembledQuery->id->eq($join2->field('authorId')));
		$assembledQuery->select($assembledQuery->name, $join2->field('title')->upper()->as('postTitle'))
			->where($assembledQuery->id->eq(1))
			->orderBy($join2->field('id')->asc());

		$assembledHandler = new class () implements WritableQuerySessionInterface {
			/** @var list<string> */
			public array $titles = [];

			public function assertWritable(RepresentationSchema $schema): void
			{
			}

			public function track(WeakMap $bindings): void
			{
				foreach ($bindings as $representation) {
					$this->titles[] = $representation->getValues()['postTitle'];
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
		$query = $this->query('users');
		$counter = (object) ['calls' => 0];
		$query->select('id', new readonly class ($counter) extends Computed {
			public function __construct(private stdClass $counter)
			{
			}

			public function name(): string
			{
				return 'boom';
			}

			public function inputs(): array
			{
				return ['name'];
			}

			public function get(array $values): string
			{
				if (++$this->counter->calls === 2) {
					throw new RuntimeException('boom on row 2');
				}

				return $values['name'];
			}
		})->orderBy($query->id->asc());

		$runtime = new LoadRuntime($query, $this->executor, $query->getRepresentationSchema(), managed: true);
		$roots = [];
		$ctxRef = null;

		try {
			foreach ($runtime->fetchRows(false, $roots) as $index => $row) {
				if ($index === 0) {
					$ctxRef = WeakReference::create($roots[0]);
				}
			}
			self::fail('Expected mid-stream exception.');
		} catch (RuntimeException $error) {
			self::assertSame('boom on row 2', $error->getMessage());
			unset($error);
		}

		unset($roots);
		$runtime->releaseSelections();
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

	public function testConstructorReorderingPreservesPerItemBindingsInManagedResults(): void
	{
		$build = function (): SelectQuery {
			$query = $this->query('users');
			$query->select('id')->where($query->id->eq(1));
			$query->posts->select('title')->orderBy($query->posts->id->asc());

			return $query;
		};

		// Managed mapping: constructor reverses posts, bindings still match each post DTO to its own Record.
		$managedTitles = [];
		$managedHandler = new class ($managedTitles) implements WritableQuerySessionInterface {
			/** @param list<string> $titles */
			public function __construct(public array &$titles)
			{
			}

			public function assertWritable(RepresentationSchema $schema): void
			{
			}

			public function track(WeakMap $bindings): void
			{
				foreach ($bindings as $dto => $representation) {
					if ($dto instanceof ReorderingAuthorDto) {
						foreach ($dto->posts as $postDto) {
							$this->titles[] = $bindings[$postDto]->getValues()['title'];
						}
					}
				}
			}
		};
		$managed = $build()->to(ReorderingAuthorDto::class)->writable($managedHandler)->fetchOne();
		self::assertInstanceOf(ReorderingAuthorDto::class, $managed);
		self::assertSame(['Second', 'First'], array_column($managed->posts, 'title'));
		self::assertSame(['Second', 'First'], $managedTitles);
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
