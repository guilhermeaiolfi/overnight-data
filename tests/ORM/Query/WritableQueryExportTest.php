<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Query;

use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Representation\TrackedRepresentation;
use ON\Data\Query\Exception\ObjectExportException;
use ON\Data\Query\Result\FetchedRow;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RelationLoadKnowledge;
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
		self::assertNull($query->getWritableResultHandler());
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

		$state = $session->representations->trackedOf($row);
		self::assertInstanceOf(TrackedRepresentation::class, $state);

		$schema = $state->schema;
		self::assertTrue($schema->hasFieldForSource([], 'id'));
		self::assertTrue($schema->hasFieldForSource([], 'name'));
		self::assertFalse($schema->hasField('postCount'));
		self::assertFalse($state->rootRecord()->has('postCount'));
		self::assertTrue($state->rootRecord()->has('postCount', $row));
		self::assertSame(2, $state->rootRecord()->get('postCount', $row));

		self::assertTrue($state->rootRecord()->has('id'));
		self::assertTrue($state->rootRecord()->has('name'));
		self::assertArrayNotHasKey('postCount', $state->fieldBaseline);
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
		self::assertSame($states[0]->schema->getPaths(), $states[1]->schema->getPaths());
	}

	public function testEachRootObjectGetsItsOwnRepresentationState(): void
	{
		$session = $this->session();
		$query = new SelectQuery(
			$this->makeRegistry()->getCollection('users'),
			new WritableExportRecordingExecutor(),
		);

		$rows = $query->to(stdClass::class)->writable($session)->fetchAll();

		$first = $session->representations->trackedOf($rows[0]);
		$second = $session->representations->trackedOf($rows[1]);

		self::assertInstanceOf(TrackedRepresentation::class, $first);
		self::assertInstanceOf(TrackedRepresentation::class, $second);
		self::assertNotSame($first, $second);
	}

	public function testNestedRelationObjectsAreTracked(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = new SelectQuery($users);
		$query->select($query->name);
		$query->posts->select('title');

		$user = new stdClass();
		$user->id = 1;
		$user->name = 'Ada';
		$post = new stdClass();
		$post->id = 10;
		$post->title = 'Hello';
		$user->posts = [$post];

		$session = SqliteMemoryHarness::create()->database->session();
		$compilation = $session->prepare($query);
		$row = new FetchedRow(['' => ['id' => 1, 'name' => 'Ada']], [
			'posts' => [new FetchedRow(['' => ['id' => 10, 'title' => 'Hello']], object: $post)],
		], $user, ['posts' => RelationLoadKnowledge::Full]);
		$session->track($query, $compilation, [$row]);

		self::assertNotNull($session->representations->trackedOf($user));
		self::assertNotNull($session->representations->trackedOf($post));
	}

	public function testProvidedSessionIsUsedWhenPassed(): void
	{
		$session = $this->session();
		$query = new SelectQuery(
			$this->makeRegistry()->getCollection('users'),
			new WritableExportRecordingExecutor(),
		);

		$rows = $query->to(stdClass::class)->writable($session)->fetchAll();

		self::assertSame($session, $query->getWritableResultHandler());
		self::assertNotNull($session->representations->trackedOf($rows[0]));
		self::assertNotNull($session->representations->trackedOf($rows[1]));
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
		self::assertSame($session, $query->getWritableResultHandler());
		self::assertNotNull($session->representations->trackedOf($row));
	}

	public function testWritableFetchOneReturningNullDoesNotTrack(): void
	{
		$session = $this->session();
		$query = new SelectQuery(
			$this->makeRegistry()->getCollection('users'),
			new WritableExportRecordingExecutor(fetchOneRow: null),
		);

		self::assertNull($query->to(stdClass::class)->writable($session)->fetchOne());
		self::assertSame($session, $query->getWritableResultHandler());
		self::assertSame([], $session->records()->recordsOf($query->getCollection()));
	}

	public function testCopyPreservesMutableAndSessionState(): void
	{
		$session = $this->session();
		$query = new SelectQuery($this->makeRegistry()->getCollection('users'));
		$query->to(stdClass::class)->writable($session);

		$copy = $query->copy();

		self::assertTrue($copy->isWritable());
		self::assertSame(stdClass::class, $copy->getResultClass());
		self::assertSame($session, $copy->getWritableResultHandler());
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

	public function testDirectTrackingRequiresExplicitCoverageEvenForEmptyCollections(): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('coverage');
		new FetchedRow(['' => ['id' => 1]], ['posts' => []], (object) ['id' => 1, 'posts' => []]);
	}

	public function testTrackAllReusesCompiledTemplateForRelatedSchemas(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = new SelectQuery($users);
		$query->select($query->name);
		$query->posts->select('title');

		$session = SqliteMemoryHarness::create()->database->session();
		$compilation = $session->prepare($query);

		$first = $this->userWithPosts(1, 'Ada', 10, 'Hello');
		$second = $this->userWithPosts(2, 'Grace', 11, 'World');

		$session->track($query, $compilation, [
			new FetchedRow(['' => ['id' => 1, 'name' => 'Ada']], [
				'posts' => [new FetchedRow(['' => ['id' => 10, 'title' => 'Hello']], object: $first->posts[0])],
			], $first, ['posts' => RelationLoadKnowledge::Full]),
			new FetchedRow(['' => ['id' => 2, 'name' => 'Grace']], [
				'posts' => [new FetchedRow(['' => ['id' => 11, 'title' => 'World']], object: $second->posts[0])],
			], $second, ['posts' => RelationLoadKnowledge::Full]),
		]);

		$firstState = $session->representations->trackedOf($first);
		$secondState = $session->representations->trackedOf($second);
		self::assertInstanceOf(TrackedRepresentation::class, $firstState);
		self::assertInstanceOf(TrackedRepresentation::class, $secondState);
		self::assertSame(RelationLoadKnowledge::Full, $secondState->relationBaselines['posts']['coverage']);

		self::assertSame(
			$firstState->schema->getRelation('posts')->getRelatedSchema(),
			$secondState->schema->getRelation('posts')->getRelatedSchema(),
		);
	}

	public function testTrackOneTracksObjectWithPrecompiledSchema(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = new SelectQuery($users);
		$query->select($query->name);

		$session = SqliteMemoryHarness::create()->database->session();
		$user = $this->userObject(1, 'Ada');
		$compilation = $session->prepare($query);

		$session->track($query, $compilation, [new FetchedRow(['' => ['id' => 1, 'name' => 'Ada']], object: $user)]);

		self::assertNotNull($session->representations->trackedOf($user));
		self::assertTrue($session->representations->trackedOf($user)?->schema->hasField('name'));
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
			$query = (new SelectQuery($users))->select('id', 'name');
			$session->track($query, $session->prepare($query), [new FetchedRow(['' => ['id' => 1]], object: $dto)]);
		}
		self::assertSame('old', $record->get('name'));
		self::assertTrue($record->has('id', $dto));
		self::assertSame(1, $record->get('id', $dto));
		self::assertFalse($record->has('name', $dto));
		$this->expectException(OutOfBoundsException::class);
		$record->get('name', $dto);
	}

	public function testReusingAnObjectForAnotherFetchedIdentityRollsBackTheRead(): void
	{
		$users = $this->makeRegistry()->getCollection('users');
		$query = new SelectQuery($users);
		$query->select('id', 'name');
		$session = $this->session();
		$schema = $session->prepare($query);
		$user = $this->userObject(1, 'Ada');
		$session->track($query, $schema, [new FetchedRow(['' => ['id' => 1, 'name' => 'Ada']], object: $user)]);
		$user->name = 'pending';

		try {
			$session->track($query, $schema, [new FetchedRow(['' => ['id' => 2, 'name' => 'Grace']], object: $user)]);
			self::fail('The existing object cannot supply its old identity for a new row.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('different fetched sources', $error->getMessage());
		}
		self::assertNull($session->records()->find($users->getKey(2)));
		self::assertSame($session->records()->find($users->getKey(1)), $session->representations->recordOf($user));
		self::assertSame('Ada', $session->representations->trackedOf($user)->fieldBaseline['name']);
		self::assertSame('pending', $user->name);
	}

	public function testTrackWithoutFetchedIdentityThrows(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = new SelectQuery($users);
		$query->select($query->name);

		$session = SqliteMemoryHarness::create()->database->session();
		$compilation = $session->prepare($query);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage("missing primary key identity");

		$session->track($query, $compilation, [new FetchedRow(['' => ['name' => 'Ada']], object: (object) ['id' => 1, 'name' => 'Ada'])]);
	}

	private function userWithPosts(int $userId, string $name, int $postId, string $title): stdClass
	{
		$user = $this->userObject($userId, $name);
		$post = new stdClass();
		$post->id = $postId;
		$post->title = $title;
		$user->posts = [$post];

		return $user;
	}

	private function userObject(int $id, string $name): stdClass
	{
		$user = new stdClass();
		$user->id = $id;
		$user->name = $name;

		return $user;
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
	 * @return list<TrackedRepresentation>
	 */
	private function representationStates(Session $session, object ...$representations): array
	{
		$states = [];

		foreach ($representations as $representation) {
			$state = $session->representations->trackedOf($representation);
			self::assertInstanceOf(TrackedRepresentation::class, $state);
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
