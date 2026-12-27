<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query;

use Closure;
use DateTimeImmutable;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Database\Query\SelectExecutor;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Relation\Load;
use ON\Data\Query\Relation\Loader\AbstractLoader;
use ON\Data\Query\Relation\Loader\MatchesByKey;
use ON\Data\Query\Result\WritableResultHandler;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;
use Tests\ON\Data\Support\StubQueryRowProjector;
use WeakMap;
use WeakReference;

final class SelectQueryFetchIsolationTest extends TestCase
{
	#[RequiresPhpExtension('pdo_sqlite')]
	public function testCopiedUnaliasedComputedSelectionKeepsExecutorValidation(): void
	{
		$query = $this->database()->database->query($this->users());
		$query->select($query->name->upper());
		$copy = $query->copy();

		$this->expectException(UnsupportedQueryException::class);
		$this->expectExceptionMessage('unaliased computed, aggregate, and subquery root selections are not supported');
		$copy->fetchAll();
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testConflictingSingularMatchesFail(): void
	{
		$harness = $this->database();
		$query = $harness->database->query($this->users())->select('id');
		$query->featuredPost->select('id')->join();
		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('Multiple records');
		$query->fetchAll();
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testChangingJoinToSeparateDoesNotReuseGeneratedJoin(): void
	{
		$harness = $this->database();
		$harness->exec('DELETE FROM posts WHERE id = 11');
		$query = $harness->database->query($this->users());
		$query->select($query->id, $query->name)->orderBy($query->id->asc());
		$query->featuredPost->select('id', 'title')->join();
		$selections = $query->getSelections()->getAll();

		self::assertSame([1, 2], array_column($query->fetchAll(), 'id'));
		$query->featuredPost->separate();
		$rows = $query->fetchAll();

		self::assertSame([1, 2, 3], array_column($rows, 'id'));
		self::assertNull($rows[2]['featuredPost']);
		self::assertSame([], $query->getJoins());
		self::assertSame($selections, $query->getSelections()->getAll());
		self::assertNotNull($query->getFetchSchema());
	}

	public function testCompletedFetchDoesNotRetainResultValues(): void
	{
		$executor = new class () implements QueryExecutorInterface {
			public ?WeakReference $value = null;

			public function fetchAll(SelectQuery $query): array
			{
				if ($query->getCollection()->getName() !== 'users') {
					return [];
				}

				$value = new DateTimeImmutable('2026-01-01');
				$this->value = WeakReference::create($value);

				return [StubQueryRowProjector::project($query, ['id' => 1, 'createdAt' => $value])];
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
		$query = new SelectQuery($this->users(), $executor);
		$query->select($query->id, $query->createdAt->as('createdOn'));
		$query->posts->select('id')->separate();
		$rows = $query->fetchAll();
		self::assertSame($executor->value->get(), $rows[0]['createdOn']);

		unset($rows);
		gc_collect_cycles();

		self::assertNull($executor->value->get());
		self::assertNotNull($query->getFetchSchema());
	}

	public function testFailedPreparedFetchLeavesBuilderUntouchedForRetry(): void
	{
		$executor = new class () implements QueryExecutorInterface {
			private bool $fail = true;

			public function fetchAll(SelectQuery $query): array
			{
				if ($this->fail) {
					$this->fail = false;

					throw new RuntimeException('Fetch failed after preparation.');
				}

				return [];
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
		$query = new SelectQuery($this->users(), $executor);
		$query->select($query->id);
		$query->featuredPost->select('id')->join();
		$selections = $query->getSelections()->getAll();

		try {
			$query->fetchAll();
			self::fail('Expected the first fetch to fail.');
		} catch (RuntimeException $exception) {
			self::assertSame('Fetch failed after preparation.', $exception->getMessage());
		}

		self::assertSame([], $query->getJoins());
		self::assertSame($selections, $query->getSelections()->getAll());
		self::assertNotNull($query->getFetchSchema());
		$query->featuredPost->separate();
		self::assertSame([], $query->fetchAll());
	}

	#[DataProvider('nestedFetchOutcomes')]
	public function testNestedIdentityFetchKeepsOuterConstraint(bool $innerFails): void
	{
		$executor = new class ($innerFails) implements QueryExecutorInterface {
			private bool $nested = false;
			public ?array $innerResult = null;

			public function __construct(private readonly bool $innerFails)
			{
			}

			public function fetchOne(SelectQuery $query): ?array
			{
				if (! $this->nested) {
					$this->nested = true;

					try {
						$this->innerResult = $query->fetchOne(2);
					} catch (RuntimeException $exception) {
						if (! $this->innerFails) {
							throw $exception;
						}
					} finally {
						$this->nested = false;
					}
				} elseif ($this->innerFails) {
					throw new RuntimeException('Inner fetch failed.');
				}

				$identity = $query->getConditionList()->getByTag(ConditionTag::IDENTITY);

				return ['id' => $identity === [] ? null : $identity[0]->getRight()->getValue()];
			}

			public function fetchAll(SelectQuery $query): array
			{
				return [];
			}

			public function iterate(SelectQuery $query): iterable
			{
				return [];
			}
		};
		$query = new SelectQuery($this->users(), $executor);
		$query->where($query->id->gt(0));

		self::assertSame(['id' => 1], $query->fetchOne(1));
		self::assertSame($innerFails ? null : ['id' => 2], $executor->innerResult);
		self::assertSame([], $query->getConditionList()->getByTag(ConditionTag::IDENTITY));
		self::assertCount(1, $query->getConditionList()->getByTag(ConditionTag::USER));
	}

	/** @return iterable<string, array{bool}> */
	public static function nestedFetchOutcomes(): iterable
	{
		yield 'success' => [false];
		yield 'caught failure' => [true];
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testWritablePreparationAndTrackingShareTheExecutedQuery(): void
	{
		$handler = new class () implements WritableResultHandler {
			public ?SelectQuery $prepared = null;
			public ?SelectQuery $tracked = null;
			public ?RepresentationSchema $preparation = null;
			public ?RepresentationSchema $trackedPreparation = null;

			public function records(): ?RecordStore
			{
				return null;
			}

			public function prepare(SelectQuery $query): RepresentationSchema
			{
				$this->prepared = $query;

				return $this->preparation = $query->projection();
			}

			public function track(SelectQuery $query, RepresentationSchema $schema, array $rows, array $observations): void
			{
				$this->tracked = $query;
				$this->trackedPreparation = $schema;
			}

			public function attach(RepresentationSchema $schema, array $objects, WeakMap $bindings): void
			{
				$this->trackedPreparation = $schema;
			}
		};
		$harness = $this->database();
		$backend = new SelectExecutor($harness->sql);
		$executedQuery = null;
		$executor = $this->createMock(QueryExecutorInterface::class);
		$executor->expects(self::once())->method('fetchAll')->willReturnCallback(
			static function (SelectQuery $query) use ($backend, &$executedQuery): array {
				$executedQuery = $query;

				return $backend->fetchAll($query);
			},
		);
		$query = new SelectQuery($this->users(), $executor);
		$query->select($query->id, $query->name->upper()->as('displayName'));
		$query->to(stdClass::class)->writable($handler);
		$objects = $query->fetchAll();

		self::assertSame('ONE', $objects[0]->displayName);
		self::assertNotSame($query, $executedQuery);
		self::assertSame($handler->prepared, $executedQuery);
		self::assertSame($handler->prepared, $handler->tracked);
		self::assertSame($handler->preparation, $handler->trackedPreparation);
		self::assertSame($handler->preparation, $query->getFetchSchema());
		self::assertSame([], $query->getJoins());
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testFetchOneReplaysEveryJoinedMemberWithoutRetainingTheJoin(): void
	{
		$harness = $this->database();
		$query = $harness->database->query($this->users())->select('id');
		$query->joinedPosts->select('title')->join();
		$query->orderBy($query->id->asc())->limit(1);
		self::assertSame(['A', 'B'], array_column($query->fetchOne()['joinedPosts'], 'title'));
		self::assertSame([], $query->getJoins());
		self::assertSame([['title' => 'C']], $query->fetchOne(2)['joinedPosts']);
	}

	private function users(): CollectionInterface
	{
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')
			->field('id', 'int')->end()->field('user_id', 'int')->end()->field('title', 'string')->end();
		$users = $definitions->collection('users')->primaryKey('id')
			->field('id', 'int')->end()->field('name', 'string')->end()->field('createdAt', 'datetime')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id');
		$users->hasMany('joinedPosts', 'posts')->innerKey('id')->outerKey('user_id')->metadata('query.loader', JoinedPosts::class);
		$users->hasOne('featuredPost', 'posts')->innerKey('id')->outerKey('user_id');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		return $users;
	}

	private function database(): SqliteMemoryHarness
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT)');
		$harness->exec("INSERT INTO users VALUES (1, 'One'), (2, 'Two'), (3, 'Three')");
		$harness->exec("INSERT INTO posts VALUES (10, 1, 'A'), (11, 1, 'B'), (12, 2, 'C')");

		return $harness;
	}
}

final class JoinedPosts extends AbstractLoader implements MatchesByKey
{
	public function fetch(Load $load): ?Closure
	{
		$load->bindSource($this->queryRelation($load));

		return null;
	}
}
