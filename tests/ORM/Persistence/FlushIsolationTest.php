<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Hook\FailureHook;
use ON\Data\ORM\Hook\FinishHook;
use ON\Data\ORM\Hook\OutcomeHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Database\Database;
use ON\Database\Exception\TransactionException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[RequiresPhpExtension('pdo_sqlite')]
final class FlushIsolationTest extends TestCase
{
	public static function provisionalReadHooks(): iterable
	{
		foreach ([ExecutionHook::After, ReportHook::BeforeCommit] as $hook) {
			foreach (['writable fetch', 'load', 'load relation', 'adopt', 'store ingest', 'identify'] as $read) {
				yield "$hook->name / $read" => [$hook, $read];
			}
		}
	}

	#[DataProvider('provisionalReadHooks')]
	public function testVetoLeavesProvisionalReadsOutOfTheSession(ExecutionHook|ReportHook $hook, string $read): void
	{
		[$database, $registry, $session] = $this->fixture();
		$posts = $registry->getCollection('posts');
		$authors = $registry->getCollection('authors');
		$relation = $authors->getRelation('posts');
		$author = (object) ['id' => 1];
		$session->load($authors, ['id' => 1], $author);
		$creation = $session->create(['author' => 1, 'title' => 'Provisional'], $posts);
		$veto = new RuntimeException('Veto');
		$first = true;
		$rejection = null;
		$dto = null;
		$session->on($hook, static function () use ($session, $posts, $relation, $author, $read, $veto, &$first, &$rejection, &$dto): void {
			if (! $first) {
				return;
			}
			$first = false;
			$row = $session->query($posts)->fetchOne(1);
			self::assertSame(['id' => 1, 'author' => 1, 'title' => 'Provisional'], $row);
			$dto = (object) $row;

			try {
				match ($read) {
					'writable fetch' => $dto = $session->query($posts)->to(stdClass::class)->writable($session)->fetchOne(1),
					'load' => $session->load($posts, $row, $dto),
					'load relation' => $session->loadRelation($relation, [1], $author),
					'adopt' => $session->adopt($dto, $session->defaultSchemaFor($posts)),
					'store ingest' => $session->recordStore->ingest($posts, $row),
					'identify' => $session->identify($posts, 1),
				};
			} catch (LogicException $error) {
				$rejection = $error;
			}

			throw $veto;
		});

		try {
			$session->flush();
			self::fail('Expected a veto.');
		} catch (RuntimeException $error) {
			self::assertSame($veto, $error);
		}

		self::assertSame([], $database->fetchAll('SELECT id FROM posts WHERE id = 1'));
		self::assertNull($session->recordStore->find($posts->getKey(['id' => 1])));
		self::assertNull($session->representations->getRecord($dto));
		self::assertFalse($creation->hasKey());
		self::assertInstanceOf(LogicException::class, $rejection);
		self::assertTrue($session->flush());
		self::assertSame(1, $creation->getKey()->getValue());
		self::assertTrue($session->flush());
		self::assertSame([['title' => 'Provisional']], $database->fetchAll('SELECT title FROM posts WHERE id = 1'));
	}

	public function testStoreConflictRollsBackSqlAndRetainsTheEditForRetry(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id')->unique('code');
		$items->field('id', 'int');
		$items->field('code', 'string');
		$registry = $definitions->build();
		$items = $registry->getCollection('items');
		$database = Database::fromPdo(new PDO('sqlite::memory:'));
		$database->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, code TEXT UNIQUE)');
		$database->sql("INSERT INTO items VALUES (1, 'a'), (2, 'b')");
		$session = new Session($database, $registry);
		$first = $session->load($items, ['id' => 1, 'code' => 'a']);
		$second = $session->load($items, ['id' => 2, 'code' => 'b']);
		$database->sql("UPDATE items SET code = 'c' WHERE id = 2");
		$session->update(['code' => 'b'], $items)->identity(1);

		try {
			$session->flush();
			self::fail('The store still has a different owner for code b.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('key', $error->getMessage());
		}

		self::assertSame(['code' => 'a'], $database->fetchOne('SELECT code FROM items WHERE id = 1'));
		self::assertSame($first, $session->recordStore->findUnique($items, ['code' => 'a']));
		self::assertSame($second, $session->recordStore->findUnique($items, ['code' => 'b']));

		$session->load($items, ['id' => 2, 'code' => 'c']);
		self::assertTrue($session->flush());
		self::assertSame(['code' => 'b'], $database->fetchOne('SELECT code FROM items WHERE id = 1'));
		self::assertSame(1, $session->recordStore->findUnique($items, ['code' => 'b'])->get('id'));
	}

	public function testBeforeReconciliationSeesCommittedIdentityWhileRegistrationIsLocked(): void
	{
		[$database, $registry, $session] = $this->fixture();
		$posts = $registry->getCollection('posts');
		$session->load($posts, ['id' => 0, 'author' => 1, 'title' => 'Original']);
		$creation = $session->create(['author' => 1, 'title' => 'New'], $posts);
		$deferred = null;
		$rejections = [];
		$afterReconciliationIdentified = null;
		$session->on(ReportHook::BeforeReconciliation, static function () use ($session, $posts, &$deferred, &$rejections): void {
			if ($deferred !== null) {
				return;
			}
			$row = $session->query($posts)->fetchOne(1);
			self::assertSame('New', $row['title']);
			$published = $session->recordStore->find($posts->getKey(1));
			self::assertSame('New', $published->get('title'));
			self::assertSame($published, $session->identify($posts, 1)->getInternalRecord());
			self::assertSame($published, $session->load($posts, $row));
			foreach ([
				static fn () => $session->identify($posts, 99),
				static fn () => $session->query($posts)->to(stdClass::class)->writable($session)->fetchOne(1),
			] as $read) {
				try {
					$read();
				} catch (LogicException $error) {
					$rejections[] = $error;
				}
			}
			$deferred = $session->update(['title' => 'Deferred'], $posts)->identity(0);
		});
		$session->on(ReportHook::AfterReconciliation, static function () use ($session, $posts, &$afterReconciliationIdentified): void {
			$afterReconciliationIdentified ??= $session->identify($posts, 99)->getInternalRecord();
		});

		self::assertTrue($session->flush());
		self::assertCount(2, $rejections);
		self::assertNotNull($afterReconciliationIdentified);
		self::assertSame($afterReconciliationIdentified, $session->recordStore->find($posts->getKey(99)));
		$projection = $session->query($posts)->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertSame($creation->getInternalRecord(), $session->representations->getRecord($projection));
		self::assertSame('Original', $database->fetchOne('SELECT title FROM posts WHERE id = 0')['title']);
		self::assertTrue($session->flush());
		self::assertSame('Deferred', $database->fetchOne('SELECT title FROM posts WHERE id = 0')['title']);
	}

	public static function rollbackModes(): iterable
	{
		yield 'veto' => [false];
		yield 'forced rollback' => [true];
	}

	#[DataProvider('rollbackModes')]
	public function testConfirmedRollbackReleasesTheOriginalBatchBeforeFailureHooks(bool $forceRollback): void
	{
		[$database, $registry, $session] = $this->fixture();
		$posts = $registry->getCollection('posts');
		$creation = $session->create(['author' => 1, 'title' => 'Retry'], $posts);
		$veto = new RuntimeException('Veto');
		$visited = [];
		$session->on(ReportHook::BeforeCommit, static function () use ($forceRollback, $veto, &$visited): void {
			if (! $forceRollback && $visited === []) {
				throw $veto;
			}
		});
		foreach ([OutcomeHook::RolledBack, FailureHook::Failed, FinishHook::Finished] as $hook) {
			$session->on($hook, static function () use ($hook, $creation, &$visited): void {
				if (count($visited) < 3) {
					$creation->identity(7);
					$visited[] = $hook->name;
				}
			});
		}

		if ($forceRollback) {
			self::assertFalse($session->flush(forceRollback: true));
		} else {
			try {
				$session->flush();
				self::fail('Expected a veto.');
			} catch (RuntimeException $error) {
				self::assertSame($veto, $error);
			}
		}

		self::assertSame(['RolledBack', 'Failed', 'Finished'], $visited);
		self::assertTrue($session->flush());
		self::assertSame([['id' => 7, 'title' => 'Retry']], $database->fetchAll("SELECT id, title FROM posts WHERE title = 'Retry'"));
	}

	public function testIndeterminateCommitKeepsTheCapturedIntentLocked(): void
	{
		$pdo = new class ('sqlite::memory:') extends PDO {
			public function commit(): bool
			{
				parent::commit();

				throw new PDOException('Lost commit confirmation');
			}
		};
		[$database, $registry, $session] = $this->fixture($pdo);
		$posts = $registry->getCollection('posts');
		$creation = $session->create(['author' => 1, 'title' => 'New'], $posts);
		$rejections = [];
		$session->on(OutcomeHook::Indeterminate, static function () use ($creation, $session, $posts, &$rejections): void {
			foreach ([
				static fn () => $creation->identity(7),
				static fn () => $session->load($posts, ['id' => 1, 'title' => 'New']),
			] as $action) {
				try {
					$action();
				} catch (LogicException $error) {
					$rejections[] = $error;
				}
			}
		});

		try {
			$session->flush();
			self::fail('Expected the indeterminate outcome.');
		} catch (TransactionException $error) {
			self::assertTrue($error->indeterminate);
		}

		self::assertCount(2, $rejections);
		self::assertFalse($creation->hasKey());
		self::assertSame(['title' => 'New'], $database->fetchOne('SELECT title FROM posts WHERE id = 1'));
	}

	public function testBeforeCommitCanAttachConfirmedDataWithoutWritingTheObjectOnRollback(): void
	{
		[$database, $registry, $session] = $this->fixture();
		$posts = $registry->getCollection('posts');
		$row = ['id' => 0, 'author' => 1, 'title' => 'Original'];
		$confirmed = $session->load($posts, $row);
		$dto = new readonly class () {
			public int $id;
			public int $author;
			public string $title;

			public function __construct()
			{
				$this->id = 0;
				$this->author = 1;
				$this->title = 'Original';
			}
		};
		$session->update(['id' => 0, 'title' => 'Edited'], $posts);
		$rejection = null;
		$session->on(ReportHook::BeforeCommit, static function () use ($session, $posts, $row, $dto, &$rejection): void {
			if ($session->representations->getRecord($dto) === null) {
				$provisional = $session->query($posts)->fetchOne(0);
				self::assertSame('Edited', $provisional['title']);

				try {
					$session->load($posts, $provisional);
				} catch (LogicException $error) {
					$rejection = $error;
				}
				$session->load($posts, $row, $dto);
			}
		});

		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame('Original', $dto->title);
		self::assertInstanceOf(LogicException::class, $rejection);
		self::assertSame($confirmed, $session->representations->getRecord($dto));
		self::assertSame('Original', $confirmed->get('title'));
		self::assertSame('Original', $database->fetchOne('SELECT title FROM posts WHERE id = 0')['title']);
		$session->ignore($dto);
		self::assertTrue($session->flush());
		self::assertSame('Edited', $session->recordStore->getCurrent($confirmed)->get('title'));
	}

	public function testDirectStoreIdentifyAndRejectedDeferredUpdateDuringFlushHook(): void
	{
		[$database, $registry, $session] = $this->fixture();
		$posts = $registry->getCollection('posts');
		$session->create(['author' => 1, 'title' => 'New'], $posts);
		$directErrors = [];
		$rejectedIntentErrors = [];
		$ran = false;

		$session->on(ReportHook::BeforeCommit, static function () use ($session, $posts, &$directErrors, &$rejectedIntentErrors, &$ran): void {
			if ($ran) {
				return;
			}
			$ran = true;

			foreach ([1, 99] as $id) {
				try {
					$session->recordStore->identify($posts->getKey($id));
				} catch (LogicException $error) {
					$directErrors[$id] = $error;
				}

				try {
					$session->update(['title' => 'Rejected'], $posts)->identity($id);
				} catch (LogicException $error) {
					$rejectedIntentErrors[$id] = $error;
				}
			}
		});

		self::assertTrue($session->flush());
		self::assertCount(2, $directErrors);
		self::assertArrayHasKey(1, $directErrors);
		self::assertArrayHasKey(99, $directErrors);
		self::assertCount(2, $rejectedIntentErrors);
		self::assertArrayHasKey(1, $rejectedIntentErrors);
		self::assertArrayHasKey(99, $rejectedIntentErrors);
		self::assertNull($session->recordStore->find($posts->getKey(99)));
		self::assertTrue($session->flush());
		self::assertSame('New', $database->fetchOne('SELECT title FROM posts WHERE id = 1')['title']);
	}

	public function testExternalStoreLockFailsClosedForUnknownSessionIdentity(): void
	{
		[$database, $registry, $session] = $this->fixture();
		$posts = $registry->getCollection('posts');
		$existing = $session->load($posts, ['id' => 0, 'author' => 1, 'title' => 'Original']);
		$session->recordStore->lock();

		try {
			self::assertSame($existing, $session->identify($posts, 0)->getInternalRecord());

			$this->expectException(LogicException::class);
			$this->expectExceptionMessage('RecordStore is locked');
			$session->identify($posts, 99);
		} finally {
			$session->recordStore->unlock();
		}
		self::assertNotNull($database->fetchOne('SELECT id FROM posts WHERE id = 0'));
	}

	/** @return array{Database, Registry, Session} */
	private function fixture(?PDO $pdo = null): array
	{
		$definitions = new Definitions();
		$authors = $definitions->collection('authors')->primaryKey('id');
		$authors->field('id', 'int');
		$authors->hasMany('posts', 'posts')->innerKey('id')->outerKey('author');
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('author', 'int');
		$posts->field('title', 'string');
		$registry = $definitions->build();
		$database = Database::fromPdo($pdo ?? new PDO('sqlite::memory:'));
		$database->sql('CREATE TABLE authors (id INTEGER PRIMARY KEY)');
		$database->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, author INTEGER NOT NULL, title TEXT NOT NULL)');
		$database->sql('INSERT INTO authors VALUES (1)');
		$database->sql("INSERT INTO posts VALUES (0, 1, 'Original')");

		return [$database, $registry, new Session($database, $registry)];
	}
}
