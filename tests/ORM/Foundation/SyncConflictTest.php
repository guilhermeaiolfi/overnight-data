<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Foundation;

use ON\Data\Definition\Definitions;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

#[RequiresPhpExtension('pdo_sqlite')]
final class SyncConflictTest extends TestCase
{
	public function testCommitRefreshesBothWritableProjectionsBeforeTheNextEdit(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec("INSERT INTO users VALUES (10, 'A1')");
		$definitions = new Definitions();
		$definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()->field('name', 'string');
		$registry = $definitions->build();
		$session = $harness->database->session($registry);
		$query = $session->query($registry->getCollection('users'))->to(stdClass::class)->writable($session);
		$first = $query->fetchOne(10);
		$second = $query->fetchOne(10);
		self::assertInstanceOf(stdClass::class, $first);
		self::assertInstanceOf(stdClass::class, $second);
		$second->name = 'A2';
		self::assertTrue($session->flush());
		self::assertSame('A2', $first->name);
		self::assertSame('A2', $second->name);

		$first->name = 'A3';
		self::assertTrue($session->flush());
		self::assertSame(['name' => 'A3'], $harness->fetchRow('SELECT name FROM users WHERE id = 10'));
		self::assertSame('A3', $second->name);
	}
}
