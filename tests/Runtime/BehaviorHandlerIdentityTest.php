<?php

declare(strict_types=1);

namespace Tests\ON\Data\Runtime;

use ON\Data\Behavior\FlushBehaviorInterface;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Hook\FinishHook;
use ON\Data\ORM\Hook\FlushHook;
use ON\Data\ORM\Hook\FlushStatus;
use ON\Data\ORM\Hook\HooksInterface;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\Support\SimpleContainer;
use ON\Database\Database;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class BehaviorHandlerIdentityTest extends TestCase
{
	public function testNestedWritesShareAttemptStateThroughCommitAndRollback(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');
		$db->sql('CREATE TABLE comments (id INTEGER PRIMARY KEY, post_id INTEGER NOT NULL, title TEXT NOT NULL)');
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')
			->field('id', 'int')->end()->field('title', 'string')->end()
			->hasMany('comments', 'comments')->innerKey('id')->outerKey('post_id')->end();
		$definitions->collection('comments')->primaryKey('id')
			->field('id', 'int')->end()->field('post_id', 'int')->end()->field('title', 'string');
		$registry = $definitions->build();
		$trace = new AttemptTraceBehavior();
		$runtime = DataRuntime::fromDatabase($db, container: new SimpleContainer([AttemptTraceBehavior::class => $trace]));
		$session = $runtime->session($registry, behaviors: $runtime->getBehaviors()->with(AttemptTraceBehavior::class));
		$session->create(['id' => 1, 'title' => 'Post', 'comments' => [['title' => 'Reply']]], $registry->getCollection('posts'));
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame([], $db->fetchAll('SELECT id FROM posts'));
		self::assertSame([], $db->fetchAll('SELECT id FROM comments'));

		self::assertTrue($session->flush());
		self::assertSame([['id' => 1]], $db->fetchAll('SELECT id FROM posts'));
		self::assertSame([['id' => 1, 'post_id' => 1]], $db->fetchAll('SELECT id, post_id FROM comments'));
		self::assertCount(2, $trace->attempts);
		self::assertNotSame($trace->attempts[0], $trace->attempts[1]);
		self::assertSame([false, true], $trace->commits);
	}
}

final class AttemptTraceBehavior implements FlushBehaviorInterface
{
	/** @var list<stdClass> */
	public array $attempts = [];
	/** @var list<bool> */
	public array $commits = [];

	public function registerFlush(HooksInterface $hooks, array $options, mixed $user): void
	{
		$token = null;
		$seen = [];
		$hooks->on(FlushHook::Before, static function () use (&$token, &$seen): void {
			$token = new stdClass();
			$seen = [];
		});
		$hooks->on(ExecutionHook::After, static function (Outcome $outcome) use (&$token, &$seen): void {
			TestCase::assertInstanceOf(stdClass::class, $token);
			$seen[$outcome->command->getCollection()->getName()] = $token;
		});
		$hooks->on(ReportHook::BeforeCommit, static function (array $outcomes) use (&$token, &$seen): void {
			TestCase::assertCount(2, $outcomes);
			TestCase::assertSame(['posts' => $token, 'comments' => $token], $seen);
		});
		$hooks->on(FinishHook::Finished, function (bool $committed, FlushStatus $status) use (&$token): void {
			$error = $status->getError();
			TestCase::assertInstanceOf(stdClass::class, $token);
			if ($committed) {
				TestCase::assertNull($error);
			} else {
				TestCase::assertInstanceOf(RuntimeException::class, $error);
			}
			$this->attempts[] = $token;
			$this->commits[] = $committed;
		});
	}
}
