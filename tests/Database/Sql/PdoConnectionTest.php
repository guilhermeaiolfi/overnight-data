<?php

declare(strict_types=1);

namespace Tests\ON\Data\Database\Sql;

use DateTimeImmutable;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Pdo\PdoConnection;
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

	public function testTransactionDepthIsZeroOutsideAndInsideRawPdoTransaction(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$connection = new PdoConnection($pdo);

		self::assertSame(0, $connection->transactionDepth());

		$pdo->beginTransaction();

		try {
			self::assertSame(0, $connection->transactionDepth());
		} finally {
			$pdo->rollBack();
		}

		self::assertSame(0, $connection->transactionDepth());
	}

	public function testPromotesAfterCommitAndAfterRollbackCallbacksAcrossMultiLevelSavepoints(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		$connection->execute('CREATE TABLE numbers (n INTEGER)');

		$events = [];
		$connection->transaction(function () use ($connection, &$events): void {
			self::assertSame(1, $connection->transactionDepth());
			$connection->onTransactionComplete(
				static function () use (&$events): void {
					$events[] = 'commit:root-1';
				},
				static function () use (&$events): void {
					$events[] = 'rollback:root-1';
				},
			);

			$connection->transaction(function () use ($connection, &$events): void {
				self::assertSame(2, $connection->transactionDepth());
				$connection->onTransactionComplete(
					static function () use (&$events): void {
						$events[] = 'commit:level1';
					},
					static function () use (&$events): void {
						$events[] = 'rollback:level1';
					},
				);

				// Level 2 rolls back; its promoted/own rollback runs LIFO, commit callbacks discarded.
				try {
					$connection->transaction(function () use ($connection, &$events): void {
						self::assertSame(3, $connection->transactionDepth());
						$connection->onTransactionComplete(
							static function () use (&$events): void {
								$events[] = 'commit:level2-aborted';
							},
							static function () use (&$events): void {
								$events[] = 'rollback:level2-a';
							},
						);

						$connection->transaction(function () use ($connection, &$events): void {
							self::assertSame(4, $connection->transactionDepth());
							$connection->onTransactionComplete(
								static function () use (&$events): void {
									$events[] = 'commit:level3-promoted-then-rolled-back';
								},
								static function () use (&$events): void {
									$events[] = 'rollback:level3';
								},
							);
							$connection->execute('INSERT INTO numbers VALUES (99)');
						});

						$connection->onTransactionComplete(
							static function (): void {
							},
							static function () use (&$events): void {
								$events[] = 'rollback:level2-b';
							},
						);

						throw new RuntimeException('abort level 2');
					});
				} catch (RuntimeException) {
				}

				$connection->execute('INSERT INTO numbers VALUES (1)');
			});

			$connection->onTransactionComplete(static function () use (&$events): void {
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
		self::assertSame(0, $connection->transactionDepth());

		// Root rollback after savepoints promotes and runs all rollback callbacks in LIFO order.
		$rollbackEvents = [];

		try {
			$connection->transaction(function () use ($connection, &$rollbackEvents): void {
				$connection->onTransactionComplete(
					static function (): void {
					},
					static function () use (&$rollbackEvents): void {
						$rollbackEvents[] = 'rb:root-1';
					},
				);
				$connection->transaction(function () use ($connection, &$rollbackEvents): void {
					$connection->onTransactionComplete(
						static function () use (&$rollbackEvents): void {
							$rollbackEvents[] = 'commit:must-not-run';
						},
						static function () use (&$rollbackEvents): void {
							$rollbackEvents[] = 'rb:child';
						},
					);
				});
				$connection->onTransactionComplete(
					static function (): void {
					},
					static function () use (&$rollbackEvents): void {
						$rollbackEvents[] = 'rb:root-2';
					},
				);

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
				$connection->onTransactionComplete(
					static function () use (&$events): void {
						$events[] = 'first';

						throw new RuntimeException('listener failure');
					},
					static function () use (&$events): void {
						$events[] = 'rollback-must-not-run';
					},
				);
				$connection->onTransactionComplete(static function () use (&$events): void {
					$events[] = 'second';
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
				$connection->onTransactionComplete(
					static function () use (&$events): void {
						$events[] = 'commit';
					},
					static function () use (&$events): void {
						$events[] = 'rollback';
					},
					static function () use (&$events): void {
						$events[] = 'indeterminate:root';
					},
				);

				$connection->transaction(function () use ($connection, $pdo, &$events): void {
					$connection->onTransactionComplete(
						static function (): void {
						},
						null,
						static function () use (&$events): void {
							$events[] = 'indeterminate:child';
						},
					);
					$pdo->commit();
				});
			});
			self::fail('Expected unexpected transaction end error.');
		} catch (RuntimeException $exception) {
			self::assertStringContainsString('ended unexpectedly', $exception->getMessage());
		}

		self::assertSame(['indeterminate:child', 'indeterminate:root'], $events);
		self::assertSame(0, $connection->transactionDepth());
	}

	public function testInactiveTransactionRejectsCallbackRegistration(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		$pdo = $connection->nativeDriver();

		$connection->transaction(static function () use ($connection): void {
			self::assertSame(1, $connection->transactionDepth());
		});

		try {
			$connection->onTransactionComplete(static function (): void {
			});
			self::fail('Expected RuntimeException when no managed transaction is active.');
		} catch (RuntimeException $exception) {
			self::assertStringContainsString('without an active managed transaction', $exception->getMessage());
		}

		$pdo->beginTransaction();

		try {
			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('without an active managed transaction');

			$connection->onTransactionComplete(static function (): void {
			});
		} finally {
			if ($pdo->inTransaction()) {
				$pdo->rollBack();
			}
		}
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
				$connection->onTransactionComplete(
					static function () use (&$events): void {
						$events[] = 'commit';
					},
					static function () use (&$events): void {
						$events[] = 'rollback';
					},
					static function () use (&$events): void {
						$events[] = 'indeterminate';
					},
				);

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
