<?php

declare(strict_types=1);

namespace Tests\ON\Data\Runtime;

use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Execution\PostCommitException;
use ON\Data\ORM\Hook\FinishHook;
use ON\Data\ORM\Hook\FlushStatus;
use ON\Data\ORM\Hook\OutcomeHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class PostCommitHookFailureTest extends TestCase
{
	#[TestWith([false])]
	#[TestWith([true])]
	public function testRollbackCleanupRunsOnlyWhenTheTransactionRollsBack(bool $failBeforeCommit): void
	{
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');
		$registry = (new Definitions())->collection('posts')->primaryKey('id')
			->field('id', 'int')->end()->field('title', 'string')->end()->end()->build();
		$posts = $registry->getCollection('posts');
		$session = DataRuntime::fromDatabase($database)->session($registry);
		$session->create(['id' => 1, 'title' => 'Staged'], $posts);
		$primary = new RuntimeException('Primary failure');
		$events = [];
		$session->on($failBeforeCommit ? ReportHook::BeforeCommit : ReportHook::Committed, static fn () => throw $primary);
		$session->forCollection($posts)->on(OutcomeHook::RolledBack, static function (Throwable $error, FlushStatus $status) use ($database, $primary, &$events): void {
			self::assertSame($primary, $error);
			self::assertCount(1, $status->getOutcomes());
			self::assertSame([], $database->fetchAll('SELECT id FROM posts'));
			$events[] = 'collection rollback';
		});
		$session->on(OutcomeHook::RolledBack, static function () use (&$events): void {
			$events[] = 'session rollback';
		});
		$session->on(FinishHook::Finished, static function (bool $committed, FlushStatus $status) use ($failBeforeCommit, $primary, &$events): never {
			self::assertSame(! $failBeforeCommit, $committed);
			self::assertSame($primary, $status->getError());
			$events[] = 'finished';

			throw new RuntimeException('Secondary cleanup failure');
		});

		try {
			$session->flush();
			self::fail('Expected the primary failure.');
		} catch (RuntimeException $error) {
			if ($failBeforeCommit) {
				self::assertSame($primary, $error);
			} else {
				self::assertInstanceOf(PostCommitException::class, $error);
				self::assertTrue($error->reconciled);
				self::assertSame($primary, $error->getPrevious());
			}
		}
		if ($failBeforeCommit) {
			self::assertSame([], $database->fetchAll('SELECT id FROM posts'));
			self::assertSame(['collection rollback', 'session rollback', 'finished'], $events);
		} else {
			self::assertSame([['id' => 1]], $database->fetchAll('SELECT id FROM posts'));
			self::assertSame(['finished'], $events);
		}
	}

	public function testFinishFailureAloneKeepsTheCommittedWriteAndDoesNotReplayIt(): void
	{
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');
		$registry = (new Definitions())->collection('posts')->primaryKey('id')
			->field('id', 'int')->end()->field('title', 'string')->end()->end()->build();
		$posts = $registry->getCollection('posts');
		$session = DataRuntime::fromDatabase($database)->session($registry);
		$creation = $session->create(['id' => 1, 'title' => 'Committed'], $posts);
		$events = [];
		$session->on(OutcomeHook::RolledBack, static function () use (&$events): void {
			$events[] = 'rollback';
		});
		$session->forCollection($posts)->on(FinishHook::Finished, static function (bool $committed, FlushStatus $status) use (&$events): never {
			self::assertTrue($committed);
			self::assertNull($status->getError());
			self::assertCount(1, $status->getOutcomes());
			$events[] = 'finish';

			throw new RuntimeException('Finish failed after commit');
		});
		self::assertTrue($session->flush());
		self::assertSame(1, $creation->getKey()->getValue());
		self::assertTrue($session->flush());
		self::assertSame(['finish'], $events);
		self::assertSame([['id' => 1, 'title' => 'Committed']], $database->fetchAll('SELECT id, title FROM posts'));
	}
}
