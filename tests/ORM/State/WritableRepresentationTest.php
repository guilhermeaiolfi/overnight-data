<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\State;

use ON\Data\Definition\Definitions;
use ON\Data\ORM\Persistence\Session;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;
use WeakReference;

#[RequiresPhpExtension('pdo_sqlite')]
final class WritableRepresentationTest extends TestCase
{
	public function testProjectionKeepsNullDistinctFromAnOmittedFieldAndDoesNotKeepTheObjectAlive(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->field('nickname', 'string');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, nickname TEXT)');
		$database->sql("INSERT INTO users VALUES (1, 'Ada', NULL)");
		$session = new Session($database, $registry);
		$query = $session->query($users);
		$dto = $query->select($query->field('nickname'))->to(stdClass::class)->writable($session)->fetchOne(1);

		self::assertInstanceOf(stdClass::class, $dto);
		self::assertTrue(property_exists($dto, 'nickname'));
		self::assertNull($dto->nickname);
		self::assertFalse(property_exists($dto, 'name'));
		$record = $session->recordStore->find($users->getKey(1));
		self::assertNotNull($record);
		self::assertTrue($record->has('nickname'));
		self::assertFalse($record->has('name'));

		$dto->nickname = 'Countess';
		self::assertTrue($session->flush());
		self::assertSame('Countess', $session->recordStore->getCurrent($record)->get('nickname'));
		self::assertSame(['name' => 'Ada', 'nickname' => 'Countess'], $database->fetchOne('SELECT name, nickname FROM users'));

		$reference = WeakReference::create($dto);
		unset($dto);

		self::assertNull($reference->get());
		self::assertSame($record->getIdentity(), $session->recordStore->find($users->getKey(1))->getIdentity());
	}

	public function testSelfJoinUsesSeparateRecordsAndLeavesAnAbsentManagerUnbound(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('manager_id', 'int');
		$users->field('name', 'string');
		$users->belongsTo('manager', 'users')->innerKey('manager_id')->outerKey('id');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, manager_id INTEGER, name TEXT NOT NULL)');
		$database->sql("INSERT INTO users VALUES (1, 2, 'Ada'), (2, NULL, 'Grace')");
		$session = new Session($database, $registry);
		$query = $session->query($users);
		$query->select($query->id, $query->name, $query->manager->name->as('managerName'))->to(stdClass::class)->writable($session);

		$ada = $query->fetchOne(1);
		$grace = $query->fetchOne(2);
		self::assertInstanceOf(stdClass::class, $ada);
		self::assertInstanceOf(stdClass::class, $grace);
		self::assertSame('Grace', $ada->managerName);
		self::assertNull($grace->managerName);
		self::assertSame(2, $session->recordStore->query($users)->count());

		$ada->managerName = 'Grace Hopper';
		self::assertTrue($session->flush());
		self::assertSame('Ada', $ada->name);
		self::assertSame('Grace Hopper', $grace->name);
		self::assertNull($grace->managerName);
		self::assertSame(
			[['id' => 1, 'name' => 'Ada'], ['id' => 2, 'name' => 'Grace Hopper']],
			$database->fetchAll('SELECT id, name FROM users ORDER BY id'),
		);
	}

	public function testExplicitPatchConfirmsOnlyOnCommitAndReusesAnIdentifiedRecord(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->field('nickname', 'string');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, nickname TEXT)');
		$database->sql("INSERT INTO users VALUES (1, 'Ada', 'Countess')");
		$session = new Session($database, $registry);
		$session->update(['nickname' => null], $users)->identity(1);
		$key = $users->getKey(1);
		$record = $session->recordStore->find($key);
		self::assertNotNull($record);
		self::assertSame(['id' => 1], $record->getFields());

		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame(['id' => 1], $record->getFields());
		self::assertSame(['nickname' => 'Countess'], $database->fetchOne('SELECT nickname FROM users'));

		self::assertTrue($session->flush());
		self::assertFalse($record->has('nickname'));
		$record = $session->recordStore->find($key);
		self::assertTrue($record->has('nickname'));
		self::assertNull($record->get('nickname'));
		self::assertSame(['name' => 'Ada', 'nickname' => null], $database->fetchOne('SELECT name, nickname FROM users'));
	}
}
