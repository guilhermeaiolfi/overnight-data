<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation;

use InvalidArgumentException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

#[RequiresPhpExtension('pdo_sqlite')]
final class RelationEditorTest extends TestCase
{
	public function testRejectingATargetFromAnotherSessionStagesNoPartialAttachment(): void
	{
		[$harness, $registry] = $this->fixture();
		$session = $harness->database->session($registry);
		$otherSession = $harness->database->session($registry);
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');
		$relation = $session->relation($session->identify($users, 1), 'posts');

		try {
			$relation->attach(10, $otherSession->identify($posts, 20));
			self::fail('Expected the foreign session reference to be rejected.');
		} catch (InvalidArgumentException $exception) {
			self::assertStringContainsString('belongs to a different Session', $exception->getMessage());
		}

		self::assertTrue($session->flush());
		self::assertSame(['user_id' => null], $harness->fetchRow('SELECT user_id FROM posts WHERE id = 10'));
		self::assertSame(['user_id' => null], $harness->fetchRow('SELECT user_id FROM posts WHERE id = 20'));
		$relation->attach(20);
		self::assertTrue($session->flush());
		self::assertSame(['user_id' => 1], $harness->fetchRow('SELECT user_id FROM posts WHERE id = 20'));
	}

	public function testFailedReplaceDoesNotConsumeTheStagedTargetCreation(): void
	{
		[$harness, $registry] = $this->fixture();
		$session = $harness->database->session($registry);
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');
		$owner = $session->identify($users, 1);
		$draft = $session->create(['id' => 30], $posts);
		$relation = $session->relation($owner, 'posts');

		try {
			$relation->replace([$draft, $owner]);
			self::fail('Expected the wrong target collection to be rejected.');
		} catch (InvalidArgumentException $exception) {
			self::assertStringContainsString("expects target collection 'posts'", $exception->getMessage());
		}

		self::assertTrue($session->flush());
		self::assertSame(['user_id' => null], $harness->fetchRow('SELECT user_id FROM posts WHERE id = 30'));
	}

	/** @return array{SqliteMemoryHarness, Registry} */
	private function fixture(): array
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER)');
		$harness->exec('INSERT INTO users VALUES (1)');
		$harness->exec('INSERT INTO posts VALUES (10, NULL), (20, NULL)');
		$definitions = new Definitions();
		$definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()
			->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(true);
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int');

		return [$harness, $definitions->build()];
	}
}
