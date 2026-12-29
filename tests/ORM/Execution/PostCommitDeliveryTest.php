<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use Closure;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Execution\PostCommitException;
use ON\Data\ORM\Hook\FailureHook;
use ON\Data\ORM\Hook\FinishHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Throwable;

#[RequiresPhpExtension('pdo_sqlite')]
final class PostCommitDeliveryTest extends TestCase
{
	#[TestWith([false])]
	#[TestWith([true])]
	public function testAfterReconciliationFailureStillDeliversCommittedBeforeFailureLifecycle(bool $failBeforeReconciliation): void
	{
		[$database, $posts, $session] = $this->fixture();
		$creation = $session->create(['title' => 'published'], $posts);
		$beforeReconciliationFailure = new RuntimeException('Pre-publication observer failed');
		$cacheFailure = new RuntimeException('Cache unavailable');
		$reportFailure = new RuntimeException('Another observer failed');
		$failureHandlerError = new RuntimeException('Error logging failed');
		$finishHandlerError = new RuntimeException('Cleanup failed');
		$primary = $failBeforeReconciliation ? $beforeReconciliationFailure : $cacheFailure;
		$events = [];

		$session->on(ReportHook::BeforeReconciliation, static function () use ($failBeforeReconciliation, $beforeReconciliationFailure, &$events): void {
			$events[] = 'before reconciliation';
			if ($failBeforeReconciliation) {
				throw $beforeReconciliationFailure;
			}
		});
		$session->forCollection($posts)->on(ReportHook::AfterReconciliation, static function () use ($cacheFailure, &$events): never {
			$events[] = 'invalidate cache';

			throw $cacheFailure;
		});
		$session->on(ReportHook::AfterReconciliation, static function () use (&$events): void {
			$events[] = 'observe reconciliation';
		});
		$session->on(ReportHook::Committed, static function () use ($reportFailure, &$events): never {
			$events[] = 'observe commit';

			throw $reportFailure;
		});
		$session->on(ReportHook::Committed, static function (array $outcomes) use ($database, $creation, &$events): void {
			self::assertFalse($database->connection()->isInTransaction());
			self::assertSame(1, $creation->getKey()->getValue());
			self::assertCount(1, $outcomes);
			self::assertTrue($outcomes[0]->applied());
			$events[] = 'audit commit';
		});
		$session->on(FailureHook::Failed, static fn () => throw $failureHandlerError);
		$session->on(FailureHook::Failed, static function (Throwable $error, string $stage) use ($primary, &$events): void {
			self::assertSame($primary, $error);
			self::assertSame('post_commit', $stage);
			$events[] = 'failed';
		});
		$session->forCollection($posts)->on(FinishHook::Finished, static fn () => throw $finishHandlerError);
		$session->forCollection($posts)->on(FinishHook::Finished, static function (bool $committed, ?Throwable $error) use ($primary, &$events): void {
			self::assertTrue($committed);
			self::assertSame($primary, $error);
			$events[] = 'finished';
		});

		$this->assertPostCommitFailure($session, $primary);
		self::assertSame(['before reconciliation', 'invalidate cache', 'observe reconciliation', 'observe commit', 'audit commit', 'failed', 'finished'], $events);
		$executor = (new ReflectionProperty(Session::class, 'executor'))->getValue($session);
		$secondary = $failBeforeReconciliation ? [$cacheFailure] : [];
		self::assertSame([...$secondary, $reportFailure, $failureHandlerError, $finishHandlerError], $executor->secondaryErrors);

		$delivered = $events;
		$writes = $database->fetchOne('SELECT total_changes() AS writes');
		self::assertTrue($session->flush());
		self::assertSame($delivered, $events);
		self::assertSame($writes, $database->fetchOne('SELECT total_changes() AS writes'));
		self::assertSame([['id' => 1, 'title' => 'published']], $database->fetchAll('SELECT * FROM posts'));
	}

	public function testCommittedFailureKeepsTheRemainingContinuationsInCooperativeOrder(): void
	{
		[, $posts, $session] = $this->fixture();
		$session->create(['title' => 'published'], $posts);
		$first = new RuntimeException('Commit observer failed');
		$later = new RuntimeException('Continuation failed');
		$events = [];

		$session->on(ReportHook::Committed, static fn () => throw $first);
		$session->on(ReportHook::Committed, static function (array $outcomes) use (&$events): Closure {
			$events[] = 'audit starts';

			return static function (array $continuedOutcomes) use (&$events, $outcomes): Closure {
				self::assertSame($outcomes, $continuedOutcomes);
				$events[] = 'audit waits';

				return static function () use (&$events): void {
					self::assertSame('notification resumes', $events[3]);
					$events[] = 'audit completes';
				};
			};
		});
		$session->on(ReportHook::Committed, static function () use ($later, &$events): Closure {
			$events[] = 'notification starts';

			return static function () use ($later, &$events): never {
				$events[] = 'notification resumes';

				throw $later;
			};
		});

		$this->assertPostCommitFailure($session, $first);
		self::assertSame(['audit starts', 'notification starts', 'audit waits', 'notification resumes', 'audit completes'], $events);
		$executor = (new ReflectionProperty(Session::class, 'executor'))->getValue($session);
		self::assertSame([$later], $executor->secondaryErrors);
	}

	public function testVetoPreventsPostCommitNotification(): void
	{
		[$database, $posts, $session] = $this->fixture();
		$session->create(['title' => 'vetoed'], $posts);
		$veto = new RuntimeException('Veto');
		$notified = false;
		$session->on(ReportHook::BeforeCommit, static fn () => throw $veto);
		$session->on(ReportHook::Committed, static function () use (&$notified): void {
			$notified = true;
		});

		try {
			$session->flush();
			self::fail('Expected the veto.');
		} catch (RuntimeException $failure) {
			self::assertSame($veto, $failure);
		}

		self::assertFalse($notified);
		self::assertSame([], $database->fetchAll('SELECT * FROM posts'));
	}

	public function testFailedPublicationPreventsPostCommitNotification(): void
	{
		[$database, $posts, $session] = $this->fixture();
		$creation = $session->create(['title' => 'published'], $posts);
		$notified = [];
		$session->on(ReportHook::BeforeReconciliation, static function () use ($creation): void {
			$creation->getInternalRecord()->confirmKey($creation->getInternalRecord()->collection->getKey(2));
		});
		$session->on(ReportHook::AfterReconciliation, static function () use (&$notified): void {
			$notified[] = 'reconciled';
		});
		$session->on(ReportHook::Committed, static function () use (&$notified): void {
			$notified[] = 'committed';
		});

		try {
			$session->flush();
			self::fail('Expected failed publication.');
		} catch (PostCommitException $failure) {
			self::assertFalse($failure->reconciled);
			self::assertInstanceOf(LogicException::class, $failure->getPrevious());
			self::assertStringContainsString('different confirmed Key', $failure->getPrevious()->getMessage());
		}

		self::assertSame([], $notified);
		self::assertSame([['id' => 1, 'title' => 'published']], $database->fetchAll('SELECT * FROM posts'));
	}

	private function assertPostCommitFailure(Session $session, Throwable $cause): void
	{
		try {
			$session->flush();
			self::fail('Expected a post-commit failure.');
		} catch (PostCommitException $failure) {
			self::assertTrue($failure->reconciled);
			self::assertSame($cause, $failure->getPrevious());
		}
	}

	/** @return array{Database, CollectionInterface, Session} */
	private function fixture(): array
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('title', 'string');
		$registry = $definitions->build();
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');

		return [$database, $registry->getCollection('posts'), new Session($database, $registry)];
	}
}
