<?php

declare(strict_types=1);

namespace Tests\ON\Data\Runtime;

use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\On;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Hook\HookScope;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\BeforeCommit;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Hook\FinishHook;
use ON\Data\ORM\Hook\FlushHook;
use ON\Data\ORM\Hook\FlushStatus;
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
		$session = $runtime->session($registry, behaviors: $runtime->getBehaviors()->forFlush(AttemptTraceBehavior::class));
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

final class AttemptTraceBehavior extends Behavior
{
	/** @var list<stdClass> */
	public array $attempts = [];
	/** @var list<bool> */
	public array $commits = [];

	#[On(FlushHook::Before)]
	public function begin(mixed $now, HookScope $scope): void
	{
		TestCase::assertNull($scope->getMetadata('token'));
		$scope->metadata('token', new stdClass());
	}

	#[On(ExecutionHook::After)]
	public function record(Outcome $outcome, HookScope $scope): void
	{
		$seen = $scope->getMetadata('seen', []);
		$seen[$outcome->command->getCollection()->getName()] = $scope->getMetadata('token');
		$scope->metadata('seen', $seen);
	}

	#[On(ReportHook::BeforeCommit)]
	public function verify(array $outcomes, BeforeCommit $scope): void
	{
		$token = $scope->getMetadata('token');
		TestCase::assertCount(2, $outcomes);
		TestCase::assertSame(['posts' => $token, 'comments' => $token], $scope->getMetadata('seen'));
	}

	#[On(FinishHook::Finished)]
	public function finish(bool $committed, FlushStatus $status): void
	{
		$token = $status->getMetadata('token');
		$error = $status->getError();
		TestCase::assertInstanceOf(stdClass::class, $token);
		if ($committed) {
			TestCase::assertNull($error);
		} else {
			TestCase::assertInstanceOf(RuntimeException::class, $error);
		}
		$this->attempts[] = $token;
		$this->commits[] = $committed;
	}
}
