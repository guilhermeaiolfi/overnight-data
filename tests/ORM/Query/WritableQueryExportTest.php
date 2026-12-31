<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Query;

use Closure;
use InvalidArgumentException;
use LogicException;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Query\Exception\ObjectExportException;
use ON\Data\Query\Result\RecordRepresentation;
use ON\Data\Query\SelectQuery;
use OutOfBoundsException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

final class WritableQueryExportTest extends TestCase
{
	public function testToStdClassFetchAllRemainsUntracked(): void
	{
		$query = new SelectQuery(
			$this->makeRegistry()->getCollection('users'),
			new WritableExportRecordingExecutor(),
		);

		$rows = $query->to(stdClass::class)->fetchAll();

		self::assertInstanceOf(stdClass::class, $rows[0]);
		self::assertFalse($query->isWritable());
		self::assertNull($query->getWritableSession());
	}

	public function testWritableWithoutToThrows(): void
	{
		$query = new SelectQuery(
			$this->makeRegistry()->getCollection('users'),
			new WritableExportRecordingExecutor(),
		);

		$this->expectException(ObjectExportException::class);
		$this->expectExceptionMessage('Writable query export requires object export; call to(...) before writable().');

		$query->writable($this->session());
	}

	public function testWritableFetchAllReturnsStdClassObjects(): void
	{
		$query = new SelectQuery(
			$this->makeRegistry()->getCollection('users'),
			new WritableExportRecordingExecutor(),
		);

		$rows = $query->to(stdClass::class)->writable($this->session())->fetchAll();

		self::assertCount(2, $rows);
		self::assertInstanceOf(stdClass::class, $rows[0]);
		self::assertSame(1, $rows[0]->id);
		self::assertSame('Ada', $rows[0]->name);
		self::assertInstanceOf(stdClass::class, $rows[1]);
		self::assertSame(2, $rows[1]->id);
	}

	public function testComputedProjectionExpressionHydratesWithoutSchemaOrStateTracking(): void
	{
		$session = $this->session();
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = new SelectQuery(
			$users,
			new WritableExportRecordingExecutor(
				fetchAllRows: [
					['id' => 1, 'name' => 'Ada', 'postCount' => 2],
				],
				fetchOneRow: ['id' => 1, 'name' => 'Ada', 'postCount' => 2],
			),
		);
		$query->select($query->id, $query->name, $query->id->count()->as('postCount'));

		$row = $query->to(stdClass::class)->writable($session)->fetchOne();

		self::assertInstanceOf(stdClass::class, $row);
		self::assertSame(1, $row->id);
		self::assertSame('Ada', $row->name);
		self::assertSame(2, $row->postCount);

		$state = $session->representations->getRepresentation($row);
		self::assertInstanceOf(RecordRepresentation::class, $state);

		$schema = $state->getSchema();
		self::assertTrue($schema->getSource([])?->hasField('id') ?? false);
		self::assertTrue($schema->getSource([])?->hasField('name') ?? false);
		self::assertFalse($schema->hasField('postCount'));
		self::assertFalse($state->getRootRecord()->has('postCount'));
		self::assertTrue($state->has('postCount'));
		self::assertSame(2, $state->get('postCount'));

		self::assertTrue($state->getRootRecord()->has('id'));
		self::assertTrue($state->getRootRecord()->has('name'));
		self::assertArrayNotHasKey('postCount', $state->getFields());
	}

	public function testWritableFetchAllTracksAllRootObjectsWithEquivalentSchemas(): void
	{
		$session = $this->session();
		$query = new SelectQuery(
			$this->makeRegistry()->getCollection('users'),
			new WritableExportRecordingExecutor(),
		);

		$rows = $query->to(stdClass::class)->writable($session)->fetchAll();

		$states = $this->representationStates($session, $rows[0], $rows[1]);

		self::assertCount(2, $states);
		self::assertSame(array_keys($states[0]->getSchema()->getNodes(flatten: true, includeImplicit: true)), array_keys($states[1]->getSchema()->getNodes(flatten: true, includeImplicit: true)));
	}

	public function testEachRootObjectGetsItsOwnRepresentationState(): void
	{
		$session = $this->session();
		$query = new SelectQuery(
			$this->makeRegistry()->getCollection('users'),
			new WritableExportRecordingExecutor(),
		);

		$rows = $query->to(stdClass::class)->writable($session)->fetchAll();

		$first = $session->representations->getRepresentation($rows[0]);
		$second = $session->representations->getRepresentation($rows[1]);

		self::assertInstanceOf(RecordRepresentation::class, $first);
		self::assertInstanceOf(RecordRepresentation::class, $second);
		self::assertNotSame($first, $second);
	}

	public function testProvidedSessionIsUsedWhenPassed(): void
	{
		$session = $this->session();
		$query = new SelectQuery(
			$this->makeRegistry()->getCollection('users'),
			new WritableExportRecordingExecutor(),
		);

		$rows = $query->to(stdClass::class)->writable($session)->fetchAll();

		self::assertSame($session, $query->getWritableSession());
		self::assertNotNull($session->representations->getRepresentation($rows[0]));
		self::assertNotNull($session->representations->getRepresentation($rows[1]));
	}

	public function testWritableFetchOneTracksSingleObject(): void
	{
		$session = $this->session();
		$query = new SelectQuery(
			$this->makeRegistry()->getCollection('users'),
			new WritableExportRecordingExecutor(),
		);

		$row = $query->to(stdClass::class)->writable($session)->fetchOne();

		self::assertInstanceOf(stdClass::class, $row);
		self::assertSame($session, $query->getWritableSession());
		self::assertNotNull($session->representations->getRepresentation($row));
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testSessionChecksRunBeforeSqlEvenForAnEmptySelection(bool $locked): void
	{
		$session = $this->session();
		$users = $this->makeRegistry()->getCollection('users');
		$executor = $this->createMock(QueryExecutorInterface::class);
		$executor->expects(self::never())->method('fetchOne');
		$query = (new SelectQuery($users, $executor))->to(stdClass::class)->writable($session);
		if ($locked) {
			$session->recordStore->lock();
			$this->expectException(LogicException::class);
			$this->expectExceptionMessage('unpublished');
		} else {
			$session->bindCollection($this->makeRegistry()->getCollection('users'));
			$this->expectException(InvalidArgumentException::class);
			$this->expectExceptionMessage('different Registry');
		}

		try {
			$query->fetchOne();
		} finally {
			if ($locked) {
				$session->recordStore->unlock();
			}
		}
	}

	public function testIndependentFetchSurvivesFailureOfTheCallingQuery(): void
	{
		$users = $this->makeRegistry()->getCollection('users');
		$session = $this->session();
		$query = (new SelectQuery($users, new WritableExportRecordingExecutor()))->to(stdClass::class)->writable($session);
		$executor = $this->createStub(QueryExecutorInterface::class);
		$inner = null;
		$executor->method('fetchOne')->willReturnCallback(static function () use ($query, &$inner): never {
			$inner = $query->fetchOne();

			throw new RuntimeException('Outer fetch failed');
		});

		try {
			(new SelectQuery($users, $executor))->to(stdClass::class)->writable($session)->fetchOne();
			self::fail('The calling query must fail.');
		} catch (RuntimeException $error) {
			self::assertSame('Outer fetch failed', $error->getMessage());
		}

		self::assertNotNull($inner);
		$record = $session->representations->getRecord($inner);
		self::assertNotNull($record);
		self::assertSame($record, $session->recordStore->find($users->getKey(1)));
	}

	public function testIndependentFetchInsideFailingConstructorSurvivesOuterFailure(): void
	{
		$users = $this->makeRegistry()->getCollection('users');
		$session = $this->session();
		$innerQuery = (new SelectQuery($users, new WritableExportRecordingExecutor(fetchOneRow: ['id' => 2, 'name' => 'Grace'])))
			->to(stdClass::class)
			->writable($session);
		$inner = null;
		ConstructorFetchAndFailDto::$onConstruct = static function () use ($innerQuery, &$inner): void {
			$inner = $innerQuery->fetchOne();

			throw new RuntimeException('Constructor failed after independent read');
		};

		try {
			(new SelectQuery($users, new WritableExportRecordingExecutor(fetchOneRow: ['id' => 1, 'name' => 'Ada'])))
				->to(ConstructorFetchAndFailDto::class)
				->writable($session)
				->fetchOne();
			self::fail('Outer constructor must fail.');
		} catch (RuntimeException $error) {
			self::assertSame('Constructor failed after independent read', $error->getPrevious()?->getMessage());
		} finally {
			ConstructorFetchAndFailDto::$onConstruct = null;
		}

		self::assertNotNull($inner);
		self::assertNotNull($session->representations->getRecord($inner));
		self::assertNotNull($session->recordStore->find($users->getKey(2)));
		self::assertNull($session->recordStore->find($users->getKey(1)));
	}

	public function testWritableFetchOneReturningNullDoesNotTrack(): void
	{
		$session = $this->session();
		$query = new SelectQuery(
			$this->makeRegistry()->getCollection('users'),
			new WritableExportRecordingExecutor(fetchOneRow: null),
		);

		self::assertNull($query->to(stdClass::class)->writable($session)->fetchOne());
		self::assertSame($session, $query->getWritableSession());
		self::assertSame([], $session->recordStore->query($query->getCollection())->getAll());
	}

	public function testCopyPreservesMutableAndSessionState(): void
	{
		$session = $this->session();
		$query = new SelectQuery($this->makeRegistry()->getCollection('users'));
		$query->to(stdClass::class)->writable($session);

		$copy = $query->copy();

		self::assertTrue($copy->isWritable());
		self::assertSame(stdClass::class, $copy->getResultClass());
		self::assertSame($session, $copy->getWritableSession());
	}

	public function testUnsupportedClassCannotReachMutable(): void
	{
		$query = new SelectQuery(
			$this->makeRegistry()->getCollection('users'),
			new WritableExportRecordingExecutor(),
		);

		$this->expectException(ObjectExportException::class);
		$this->expectExceptionMessage('Object export class "App\\User" does not exist.');

		$query->to('App\\User')->writable($this->session());
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testPartialInputCannotExposeAnOlderSessionValueThroughTheNewDto(bool $manual): void
	{
		$users = $this->makeRegistry()->getCollection('users');
		$session = SqliteMemoryHarness::create()->database->session();
		$record = $session->load($users, ['id' => 1, 'name' => 'old']);
		$dto = (object) ['id' => 1];
		if ($manual) {
			$session->load($users, ['id' => 1], $dto);
		} else {
			$query = new SelectQuery($users, new WritableExportRecordingExecutor(fetchOneRow: ['id' => 1]));
			$dto = $query->select('id', 'name')->to(stdClass::class)->writable($session)->fetchOne(1);
		}
		$rep = $session->representations->getRepresentation($dto);
		self::assertSame('old', $record->get('name'));
		self::assertSame($record, $rep->getRootRecord());
		self::assertTrue($rep->has('id'));
		self::assertSame(1, $rep->get('id'));
		self::assertFalse($rep->has('name'));
		$this->expectException(OutOfBoundsException::class);
		$rep->get('name');
	}

	private function session(): Session
	{
		return SqliteMemoryHarness::create()->database->session();
	}

	private function makeRegistry(): Registry
	{
		$definitions = new Definitions();

		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();

		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->end();

		$definitions->getCollection('users')
			->hasMany('posts', 'posts')
			->innerKey('id')
			->outerKey('user_id');
		$registry = $definitions->build();

		return $registry;
	}

	/**
	 * @return list<RecordRepresentation>
	 */
	private function representationStates(Session $session, object ...$representations): array
	{
		$states = [];

		foreach ($representations as $representation) {
			$state = $session->representations->getRepresentation($representation);
			self::assertInstanceOf(RecordRepresentation::class, $state);
			$states[] = $state;
		}

		return $states;
	}
}

final class WritableExportRecordingExecutor implements QueryExecutorInterface
{
	/**
	 * @param list<array<string, mixed>> $fetchAllRows
	 */
	public function __construct(
		private readonly array $fetchAllRows = [
			['id' => 1, 'name' => 'Ada'],
			['id' => 2, 'name' => 'Grace'],
		],
		private readonly ?array $fetchOneRow = ['id' => 1, 'name' => 'Ada'],
	) {
	}

	public function fetchAll(SelectQuery $query): array
	{
		return $this->fetchAllRows;
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		return $this->fetchOneRow;
	}

	public function iterate(SelectQuery $query): iterable
	{
		yield from $this->fetchAllRows;
	}
}

final class ConstructorFetchAndFailDto
{
	/** @var ?Closure(): void */
	public static ?Closure $onConstruct = null;

	public function __construct(
		public int $id,
		public string $name,
	) {
		if (self::$onConstruct !== null) {
			(self::$onConstruct)();
		}
	}
}
