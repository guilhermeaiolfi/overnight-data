<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Definition\Definitions;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class SessionRollbackTest extends TestCase
{
	#[TestWith([CommandHook::Enrich])]
	#[TestWith([ReportHook::BeforeCommit])]
	public function testRetriesKeepRecordAndProjectionIdentityAndPendingLinks(CommandHook|ReportHook $stage): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER REFERENCES users(id))');
		$db->sql("INSERT INTO users VALUES (1, 'Ada')");
		$db->sql('INSERT INTO posts VALUES (2, NULL)');
		$definitions = new Definitions();
		$definitions->collection('users')->primaryKey('id')
			->field('id', 'int')->end()->field('name', 'string')->end()
			->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id');
		$definitions->collection('posts')->primaryKey('id')
			->field('id', 'int')->end()->field('user_id', 'int')->nullable(true)->end();
		$registry = $definitions->build();
		$session = new Session($db, $registry);
		$users = $registry->getCollection('users');
		$key = $users->getKey(1);
		$dto = $session->query($users)->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $dto);
		$record = $session->recordStore->find($key);
		self::assertNotNull($record);
		$dto->name = 'Grace';
		$session->relation($dto, 'posts')->attach(2);
		$rejection = new RuntimeException('Retry');
		$reject = true;
		$session->on($stage, static function () use (&$reject, $rejection): void {
			if ($reject) {
				throw $rejection;
			}
		});

		for ($i = 0; $i < 2; ++$i) {
			try {
				$session->flush();
				self::fail('The hook must reject this attempt.');
			} catch (RuntimeException $exception) {
				self::assertSame($rejection, $exception);
			}
			self::assertSame($record, $session->recordStore->find($key));
			self::assertSame('Ada', $record->get('name'));
			self::assertSame('Grace', $dto->name);
			self::assertSame(['name' => 'Ada', 'user_id' => null], $db->fetchOne('SELECT name, user_id FROM users CROSS JOIN posts'));
		}

		$reject = false;
		self::assertTrue($session->flush());
		self::assertSame($record->getIdentity(), $session->recordStore->find($key)->getIdentity());
		self::assertSame('Grace', $session->recordStore->getCurrent($record)->get('name'));
		self::assertSame(['name' => 'Grace', 'user_id' => 1], $db->fetchOne('SELECT name, user_id FROM users CROSS JOIN posts'));
	}
}
