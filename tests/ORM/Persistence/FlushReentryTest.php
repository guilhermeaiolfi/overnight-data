<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Execution\PostCommitException;
use ON\Data\ORM\Hook\FailureHook;
use ON\Data\ORM\Hook\FlushHook;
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

#[RequiresPhpExtension('pdo_sqlite')]
final class FlushReentryTest extends TestCase
{
	public function testBeforeHookCannotCommitTheBatchBeforeTheOuterVeto(): void
	{
		[$database, $registry, $session] = $this->fixture();
		$intent = $session->create(['title' => 'retry'], $registry->getCollection('posts'));
		$veto = new RuntimeException('Outer veto');
		$beforeCalls = 0;
		$reenter = true;
		$rejection = null;
		$session->on(FlushHook::Before, static function () use ($session, $veto, &$beforeCalls, &$reenter, &$rejection): void {
			++$beforeCalls;
			if (! $reenter) {
				return;
			}

			$reenter = false;

			try {
				$session->flush();
			} catch (LogicException $error) {
				$rejection = $error;
			}

			throw $veto;
		});

		try {
			$session->flush();
			self::fail('Expected the outer veto.');
		} catch (RuntimeException $error) {
			self::assertSame($veto, $error);
		}

		self::assertSame([], $this->titles($database));
		self::assertFalse($intent->hasKey());
		self::assertSame(1, $beforeCalls);
		self::assertSame('A flush is already in progress on this Session.', $rejection?->getMessage());

		self::assertTrue($session->flush());
		self::assertTrue($intent->hasKey());
		self::assertTrue($session->flush());
		self::assertSame(['retry'], $this->titles($database));
	}

	public static function postCommitHooks(): iterable
	{
		yield 'before reconciliation' => [ReportHook::BeforeReconciliation];
		yield 'committed' => [ReportHook::Committed];
	}

	#[DataProvider('postCommitHooks')]
	public function testPostCommitHookCanQueueWorkForTheNextFlush(ReportHook $hook): void
	{
		[$database, $registry, $session] = $this->fixture();
		$posts = $registry->getCollection('posts');
		$committed = $session->create(['title' => 'committed'], $posts);
		$deferred = null;
		$beforeCalls = 0;
		$session->on(FlushHook::Before, static function () use (&$beforeCalls): void {
			++$beforeCalls;
		});
		$session->on($hook, static function () use ($session, $posts, &$deferred): void {
			if ($deferred !== null) {
				return;
			}

			$deferred = $session->create(['title' => 'deferred'], $posts);
			$session->flush();
		});

		try {
			$session->flush();
			self::fail('Expected post-commit reentry to fail.');
		} catch (PostCommitException $error) {
			self::assertTrue($error->reconciled);
			self::assertInstanceOf(LogicException::class, $error->getPrevious());
			self::assertSame('A flush is already in progress on this Session.', $error->getPrevious()->getMessage());
		}

		self::assertSame(1, $beforeCalls);
		self::assertSame(['committed'], $this->titles($database));
		self::assertTrue($committed->hasKey());
		self::assertFalse($deferred?->hasKey());

		self::assertTrue($session->flush());
		self::assertTrue($deferred?->hasKey());
		self::assertTrue($session->flush());
		self::assertSame(['committed', 'deferred'], $this->titles($database));
	}

	public function testBeforeHookCanFlushAnotherSession(): void
	{
		[$database, $registry, $session] = $this->fixture();
		$otherSession = new Session($database, $registry);
		$posts = $registry->getCollection('posts');
		$otherSession->create(['title' => 'inner'], $posts);
		$session->create(['title' => 'outer'], $posts);
		$session->on(FlushHook::Before, static function () use ($otherSession): void {
			self::assertTrue($otherSession->flush());
		});

		self::assertTrue($session->flush());
		self::assertSame(['inner', 'outer'], $this->titles($database));
	}

	public function testFailureHookKeepsTheIndeterminateOutcomeMessage(): void
	{
		$pdo = new class ('sqlite::memory:') extends PDO {
			public function commit(): bool
			{
				parent::commit();

				throw new PDOException('Lost commit confirmation');
			}
		};
		[$database, $registry, $session] = $this->fixture($pdo);
		$session->create(['title' => 'committed'], $registry->getCollection('posts'));
		$rejection = null;
		$session->on(FailureHook::Failed, static function () use ($session, &$rejection): void {
			try {
				$session->flush();
			} catch (LogicException $error) {
				$rejection = $error;
			}
		});

		try {
			$session->flush();
			self::fail('Expected indeterminate commit.');
		} catch (TransactionException $error) {
			self::assertTrue($error->indeterminate);
		}

		self::assertStringContainsString('outcome is indeterminate', $rejection?->getMessage() ?? '');
		self::assertSame(['committed'], $this->titles($database));
	}

	public function testFailureHookKeepsTheReconciliationCorruptionMessage(): void
	{
		[$database, $registry, $session] = $this->fixture();
		$posts = $registry->getCollection('posts');
		$creation = $session->create(['title' => 'committed'], $posts);
		$session->on(ReportHook::BeforeReconciliation, static function () use ($creation): void {
			$creation->getInternalRecord()->confirmKey($creation->getInternalRecord()->collection->getKey(2));
		});
		$rejection = null;
		$session->on(FailureHook::Failed, static function () use ($session, &$rejection): void {
			try {
				$session->flush();
			} catch (LogicException $error) {
				$rejection = $error;
			}
		});

		try {
			$session->flush();
			self::fail('Expected a post-commit publication failure.');
		} catch (PostCommitException $error) {
			self::assertFalse($error->reconciled);
			self::assertStringContainsString('different confirmed Key', $error->getPrevious()?->getMessage() ?? '');
		}

		self::assertStringContainsString('reconciliation failed', $rejection?->getMessage() ?? '');
		self::assertSame(['committed'], $this->titles($database));
	}

	/** @return array{Database, Registry, Session} */
	private function fixture(?PDO $pdo = null): array
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('title', 'string');
		$registry = $definitions->build();
		$database = Database::fromPdo($pdo ?? new PDO('sqlite::memory:'));
		$database->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');

		return [$database, $registry, new Session($database, $registry)];
	}

	/** @return list<string> */
	private function titles(Database $database): array
	{
		return array_column($database->fetchAll('SELECT title FROM posts ORDER BY id'), 'title');
	}
}
