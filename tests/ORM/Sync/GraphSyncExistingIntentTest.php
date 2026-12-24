<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Sync;

use ON\Data\Definition\Definitions;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Database\Exception\QueryExecutionException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

#[RequiresPhpExtension('pdo_sqlite')]
final class GraphSyncExistingIntentTest extends TestCase
{
	#[TestWith([false, false])]
	#[TestWith([true, false])]
	#[TestWith([true, true])]
	public function testNestedAssignedCompositeIdentityRequiresExplicitWriteIntent(bool $existing, bool $duplicate): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE posts (tenant INTEGER, id INTEGER, title TEXT, user_id INTEGER, PRIMARY KEY (tenant, id))');
		$harness->exec("INSERT INTO users VALUES (10, 'Original')");
		if ($existing) {
			$harness->exec("INSERT INTO posts VALUES (7, 99, 'Existing', 10)");
		}
		$definitions = new Definitions();
		$definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()->field('name', 'string')->end()
			->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id');
		$definitions->collection('posts')->primaryKey('tenant', 'id')->field('tenant', 'int')->end()
			->field('id', 'int')->end()->field('title', 'string')->end()->field('user_id', 'int');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$session = $harness->database->session($registry);
		$operations = [];
		$session->forCollection('posts')->on(CommandHook::BeforeExecute, static function (Command $command) use (&$operations): void {
			$operations[] = $command->kind;
		});
		$post = (object) ['tenant' => 7, 'id' => 99, 'title' => 'Submitted'];
		$owner = (object) ['id' => 10, 'name' => 'Changed', 'posts' => [$post]];
		$posts = $registry->getCollection('posts');
		if ($existing) {
			if ($duplicate) {
				$session->create($post, $posts);
			} else {
				$session->update($post, $posts);
			}
			$session->update($owner, $users);
		} else {
			$session->update($owner, $users);

			try {
				$session->flush();
				self::fail('Expected the ambiguous child identity to be rejected.');
			} catch (RuntimeException $exception) {
				self::assertStringContainsString("Ambiguous identity on 'posts'", $exception->getMessage());
			}
			self::assertSame([], $operations);
			self::assertNull($harness->fetchRow('SELECT id FROM posts'));
			$session->create($post, $posts);
		}

		self::assertSame(['name' => 'Original'], $harness->fetchRow('SELECT name FROM users WHERE id = 10'));
		if ($duplicate) {
			$this->expectException(QueryExecutionException::class);
			$this->expectExceptionMessage('UNIQUE constraint failed');

			try {
				$session->flush();
			} finally {
				self::assertSame([ChangeOperation::Create], $operations);
				self::assertSame(['title' => 'Existing', 'user_id' => 10], $harness->fetchRow('SELECT title, user_id FROM posts WHERE tenant = 7 AND id = 99'));
				self::assertSame(['name' => 'Original'], $harness->fetchRow('SELECT name FROM users WHERE id = 10'));
			}

			return;
		}

		self::assertTrue($session->flush());
		self::assertSame([$existing ? ChangeOperation::Update : ChangeOperation::Create], $operations);
		self::assertSame(['title' => 'Submitted', 'user_id' => 10], $harness->fetchRow('SELECT title, user_id FROM posts WHERE tenant = 7 AND id = 99'));
		self::assertSame(['name' => 'Changed'], $harness->fetchRow('SELECT name FROM users WHERE id = 10'));
	}
}
