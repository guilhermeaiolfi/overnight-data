<?php

declare(strict_types=1);

namespace Tests\ON\Data\Database\Sql;

use DateTimeImmutable;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Pdo\PdoConnection;
use ON\Data\Transaction\TransactionScopeInterface;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[RequiresPhpExtension('pdo_sqlite')]
final class PdoConnectionTest extends TestCase
{
	public function testBindsParametersWithTheirStorageTypes(): void
	{
		$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
		$connection = new PdoConnection($pdo);
		$blob = fopen('php://memory', 'w+b');
		self::assertIsResource($blob);
		fwrite($blob, "a\0b");
		rewind($blob);

		self::assertSame(DatabaseFamily::Sqlite, $connection->family());
		self::assertSame($pdo, $connection->nativeDriver());
		self::assertSame(PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(PDO::ATTR_ERRMODE));
		self::assertSame(
			['n' => 'null', 'b' => 'integer', 'i' => 'integer', 's' => 'text', 'lob' => 'blob'],
			$connection->fetchOne(
				'SELECT typeof(?) AS n, typeof(?) AS b, typeof(?) AS i, typeof(?) AS s, typeof(?) AS lob',
				[null, false, 7, '007', $blob],
			),
		);
		fclose($blob);
	}

	public function testIterationStartsOnDemandAndReleasesDiscardedCursor(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		$rows = $connection->iterate('SELECT n FROM numbers ORDER BY n');
		$connection->execute('CREATE TABLE numbers (n INTEGER)');
		$connection->execute('INSERT INTO numbers VALUES (1), (2)');

		foreach ($rows as $row) {
			self::assertSame(['n' => 1], $row);

			break;
		}
		unset($rows);

		$connection->execute('DROP TABLE numbers');
		self::assertSame([], $connection->fetchAll("SELECT name FROM sqlite_master WHERE name = 'numbers'"));
	}

	public function testRawDateTimeParametersUseUtc(): void
	{
		$timezone = date_default_timezone_get();
		date_default_timezone_set('America/Sao_Paulo');

		try {
			$connection = new PdoConnection(new PDO('sqlite::memory:'));
			$timestamp = new DateTimeImmutable('2026-11-24 00:30:00+00:00');

			self::assertSame(
				['ts' => '2026-11-24 00:30:00'],
				$connection->fetchOne('SELECT ? AS ts', [$timestamp]),
			);
		} finally {
			date_default_timezone_set($timezone);
		}
	}

	public function testFailureInsideCallerTransactionRollsBackOnlyInnerWork(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$connection = new PdoConnection($pdo);
		$connection->execute('CREATE TABLE numbers (n INTEGER)');
		$pdo->beginTransaction();
		$connection->execute('INSERT INTO numbers VALUES (?)', [1]);

		$failure = new RuntimeException('fail nested write');

		try {
			$connection->transaction(function () use ($connection, $failure): void {
				$connection->execute('INSERT INTO numbers VALUES (?)', [2]);

				throw $failure;
			});
			self::fail('Expected the nested transaction to throw.');
		} catch (RuntimeException $error) {
			self::assertSame($failure, $error);
		}

		self::assertTrue($pdo->inTransaction());
		self::assertSame('saved', $connection->transaction(function () use ($connection): string {
			$connection->execute('INSERT INTO numbers VALUES (?)', [3]);

			return 'saved';
		}));
		$pdo->commit();
		self::assertSame([['n' => 1], ['n' => 3]], $connection->fetchAll('SELECT n FROM numbers ORDER BY n'));
	}

	public function testCurrentTransactionReturnsNullOutsideAndInsideRawPdoTransaction(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$connection = new PdoConnection($pdo);

		self::assertNull($connection->currentTransaction());

		$pdo->beginTransaction();

		try {
			self::assertNull($connection->currentTransaction());
		} finally {
			$pdo->rollBack();
		}

		self::assertNull($connection->currentTransaction());
	}

	public function testPromotesAfterCommitAndAfterRollbackCallbacksAcrossMultiLevelSavepoints(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		$connection->execute('CREATE TABLE numbers (n INTEGER)');

		$events = [];
		$connection->transaction(function () use ($connection, &$events): void {
			$rootScope = $connection->currentTransaction();
			self::assertInstanceOf(TransactionScopeInterface::class, $rootScope);
			$rootScope->afterCommit(static function () use (&$events): void {
				$events[] = 'commit:root-1';
			});
			$rootScope->afterRollback(static function () use (&$events): void {
				$events[] = 'rollback:root-1';
			});

			$connection->transaction(function () use ($connection, $rootScope, &$events): void {
				$level1 = $connection->currentTransaction();
				self::assertInstanceOf(TransactionScopeInterface::class, $level1);
				self::assertNotSame($rootScope, $level1);
				$level1->afterCommit(static function () use (&$events): void {
					$events[] = 'commit:level1';
				});
				$level1->afterRollback(static function () use (&$events): void {
					$events[] = 'rollback:level1';
				});

				// Level 2 rolls back; its promoted/own rollback runs LIFO, commit callbacks discarded.
				try {
					$connection->transaction(function () use ($connection, $level1, &$events): void {
						$level2 = $connection->currentTransaction();
						self::assertInstanceOf(TransactionScopeInterface::class, $level2);
						self::assertNotSame($level1, $level2);
						$level2->afterCommit(static function () use (&$events): void {
							$events[] = 'commit:level2-aborted';
						});
						$level2->afterRollback(static function () use (&$events): void {
							$events[] = 'rollback:level2-a';
						});

						$connection->transaction(function () use ($connection, &$events): void {
							$level3 = $connection->currentTransaction();
							self::assertInstanceOf(TransactionScopeInterface::class, $level3);
							$level3->afterCommit(static function () use (&$events): void {
								$events[] = 'commit:level3-promoted-then-rolled-back';
							});
							$level3->afterRollback(static function () use (&$events): void {
								$events[] = 'rollback:level3';
							});
							$connection->execute('INSERT INTO numbers VALUES (99)');
						});

						$level2->afterRollback(static function () use (&$events): void {
							$events[] = 'rollback:level2-b';
						});

						throw new RuntimeException('abort level 2');
					});
				} catch (RuntimeException) {
				}

				$connection->execute('INSERT INTO numbers VALUES (1)');
			});

			$rootScope->afterCommit(static function () use (&$events): void {
				$events[] = 'commit:root-2';
			});
		});

		self::assertSame([
			'rollback:level2-b',
			'rollback:level3',
			'rollback:level2-a',
			'commit:root-1',
			'commit:level1',
			'commit:root-2',
		], $events);
		self::assertSame([['n' => 1]], $connection->fetchAll('SELECT n FROM numbers'));
		self::assertNull($connection->currentTransaction());

		// Root rollback after savepoints promotes and runs all rollback callbacks in LIFO order.
		$rollbackEvents = [];

		try {
			$connection->transaction(function () use ($connection, &$rollbackEvents): void {
				$connection->currentTransaction()?->afterRollback(static function () use (&$rollbackEvents): void {
					$rollbackEvents[] = 'rb:root-1';
				});
				$connection->transaction(function () use ($connection, &$rollbackEvents): void {
					$connection->currentTransaction()?->afterRollback(static function () use (&$rollbackEvents): void {
						$rollbackEvents[] = 'rb:child';
					});
					$connection->currentTransaction()?->afterCommit(static function () use (&$rollbackEvents): void {
						$rollbackEvents[] = 'commit:must-not-run';
					});
				});
				$connection->currentTransaction()?->afterRollback(static function () use (&$rollbackEvents): void {
					$rollbackEvents[] = 'rb:root-2';
				});

				throw new RuntimeException('abort root');
			});
		} catch (RuntimeException) {
		}

		self::assertSame(['rb:root-2', 'rb:child', 'rb:root-1'], $rollbackEvents);
	}

	public function testAfterCommitListenerFailureDrainsRemainingListenersWithoutRollback(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		$connection->execute('CREATE TABLE numbers (n INTEGER)');
		$events = [];

		try {
			$connection->transaction(function () use ($connection, &$events): void {
				$scope = $connection->currentTransaction();
				self::assertNotNull($scope);
				$scope->afterCommit(static function () use (&$events): void {
					$events[] = 'first';

					throw new RuntimeException('listener failure');
				});
				$scope->afterCommit(static function () use (&$events): void {
					$events[] = 'second';
				});
				$scope->afterRollback(static function () use (&$events): void {
					$events[] = 'rollback-must-not-run';
				});
				$connection->execute('INSERT INTO numbers VALUES (42)');
			});
			self::fail('Expected listener exception.');
		} catch (RuntimeException $exception) {
			self::assertSame('listener failure', $exception->getMessage());
		}

		self::assertSame(['first', 'second'], $events);
		self::assertSame([['n' => 42]], $connection->fetchAll('SELECT n FROM numbers'));
		self::assertFalse($connection->isInTransaction());
	}

	public function testUnexpectedTransactionDisappearanceInvokesAfterIndeterminate(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$connection = new PdoConnection($pdo);
		$events = [];

		try {
			$connection->transaction(function () use ($connection, $pdo, &$events): void {
				$scope = $connection->currentTransaction();
				self::assertNotNull($scope);
				$scope->afterCommit(static function () use (&$events): void {
					$events[] = 'commit';
				});
				$scope->afterRollback(static function () use (&$events): void {
					$events[] = 'rollback';
				});
				$scope->afterIndeterminate(static function () use (&$events): void {
					$events[] = 'indeterminate:root';
				});

				$connection->transaction(function () use ($connection, $pdo, &$events): void {
					$child = $connection->currentTransaction();
					self::assertNotNull($child);
					$child->afterIndeterminate(static function () use (&$events): void {
						$events[] = 'indeterminate:child';
					});
					$pdo->commit();
				});
			});
			self::fail('Expected unexpected transaction end error.');
		} catch (RuntimeException $exception) {
			self::assertStringContainsString('ended unexpectedly', $exception->getMessage());
		}

		self::assertSame(['indeterminate:child', 'indeterminate:root'], $events);
		self::assertNull($connection->currentTransaction());
	}

	public function testInactiveTransactionScopeRejectsCallbackRegistration(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		$capturedScope = null;

		$connection->transaction(function () use ($connection, &$capturedScope): void {
			$capturedScope = $connection->currentTransaction();
		});

		self::assertInstanceOf(TransactionScopeInterface::class, $capturedScope);
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('inactive transaction scope');

		$capturedScope->afterCommit(static function (): void {
		});
	}

	public function testDeferredForeignKeyCommitFailureInvokesAfterRollback(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		$connection->execute('PRAGMA foreign_keys = ON');
		$connection->execute('CREATE TABLE owners (id INTEGER PRIMARY KEY)');
		$connection->execute('CREATE TABLE children (id INTEGER PRIMARY KEY, owner_id INTEGER REFERENCES owners(id) DEFERRABLE INITIALLY DEFERRED)');

		$events = [];

		try {
			$connection->transaction(function () use ($connection, &$events): void {
				$scope = $connection->currentTransaction();
				self::assertNotNull($scope);
				$scope->afterCommit(static function () use (&$events): void {
					$events[] = 'commit';
				});
				$scope->afterRollback(static function () use (&$events): void {
					$events[] = 'rollback';
				});
				$scope->afterIndeterminate(static function () use (&$events): void {
					$events[] = 'indeterminate';
				});

				$connection->execute('INSERT INTO children VALUES (1, 999)');
			});
			self::fail('Expected deferred FK failure on commit.');
		} catch (PDOException) {
		}

		self::assertSame(['rollback'], $events);
		self::assertFalse($connection->isInTransaction());
		self::assertSame([], $connection->fetchAll('SELECT * FROM children'));
	}
}
