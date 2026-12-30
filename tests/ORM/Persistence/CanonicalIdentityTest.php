<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\RepresentationSchema;
use ON\Database\Database;
use PHPUnit\Framework\TestCase;
use stdClass;

final class CanonicalIdentityTest extends TestCase
{
	private function definitions(): Registry
	{
		$definitions = new Definitions();
		foreach (['images', 'copies'] as $name) {
			$collection = $definitions->collection($name)->primaryKey('newsId', 'imageId');
			$collection->field('imageId', 'int')->column('id');
			$collection->field('newsId', 'int')->column('news_id');
		}

		return $definitions->build();
	}

	public function testSameKeyForLogicalFieldsAndRecordInDefinitionOrder(): void
	{
		$images = $this->definitions()->getCollection('images');
		$session = new Session(Database::sqliteMemory());
		$logical = $images->getKey(['imageId' => 16, 'newsId' => 9]);
		$record = $session->load($images, ['imageId' => 16, 'newsId' => 9]);
		$key = $record->getKey();
		self::assertTrue($logical->equals($key));
		self::assertSame($logical->getHash(), $key->getHash());
		self::assertSame(['newsId' => 9, 'imageId' => 16], $key->getValues());
		self::assertSame($key, $session->identify($images, $logical)->getKey());
		self::assertSame($key, $session->identify($images, ['imageId' => 16, 'newsId' => 9])->getKey());
	}

	public function testLoadRejectsStorageNames(): void
	{
		$images = $this->definitions()->getCollection('images');
		$session = new Session(Database::sqliteMemory());
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Unknown field');
		$session->load($images, ['news_id' => 9, 'id' => 16]);
	}

	public function testColumnOverlappingAnotherFieldDoesNotAliasRecordValues(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('itemId')->unique('id');
		$items->field('itemId', 'int')->column('id');
		$items->field('id', 'string')->column('external_code');
		$items = $definitions->build()->getCollection('items');
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, external_code TEXT UNIQUE)');
		$database->sql("INSERT INTO items VALUES (7, 'A')");
		$session = new Session($database, $items->getRegistry());
		$dto = (object) ['itemId' => 7, 'id' => 'A'];
		$row = $session->load($items, ['itemId' => 7, 'id' => 'A'], $dto);
		self::assertSame(['itemId' => 7, 'id' => 'A'], $session->representations->getRepresentation($dto)->getValues());
		$other = clone $dto;
		$session->adopt($other, $session->defaultSchemaFor($items), $items->getKey(7));
		self::assertSame($row, $session->representations->getRecord($other));
		self::assertSame(['itemId' => 7, 'id' => 'A'], $row->getFields());
		self::assertSame(['itemId' => 7], $row->getKey()?->getValues());
		self::assertSame('itemId', $row->ref('itemId')->getFieldName());
		self::assertSame('A', $row->get('id'));
		self::assertSame($row, $session->recordStore->query(new RecordSlice($items, ['id'], ['A']))->getOne());
		self::assertSame($row, $session->recordStore->find($items->getKey(7)));
		self::assertFalse($row->has('external_code'));
		$session->update($dto);
		self::assertTrue($session->flush());
		self::assertSame(['n' => 1], $database->fetchOne('SELECT total_changes() AS n'));
		$dto->id = 'C';
		$session->update($dto);
		self::assertTrue($session->flush());
		self::assertSame(['id' => 7, 'external_code' => 'C'], $database->fetchOne('SELECT * FROM items'));
		self::assertSame('C', $session->recordStore->getCurrent($row)->get('id'));
		$created = $session->create(['itemId' => 8, 'id' => 'B'], $items);
		self::assertTrue($session->flush());
		self::assertSame(8, $created->getInternalRecord()->get('itemId'));
		self::assertSame('B', $created->getInternalRecord()->get('id'));
	}

	public function testProjectionNamesWriteOnlyTheUnderlyingField(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('firstName', 'string')->column('first_name');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, first_name TEXT)');
		$session = new Session($db, $registry);
		$query = $session->query($users);
		$query->select($query->id, $query->firstName->as('givenName'));
		$schema = $query->getRepresentationSchema();
		$created = $session->create(['id' => 7, 'givenName' => 'Ada'], $schema);
		$session->flush();

		$user = $query->to(stdClass::class)->writable($session)->fetchOne(7);
		self::assertSame('Ada', $user->givenName);
		$user->givenName = 'Grace';
		$session->flush();
		self::assertSame(['first_name' => 'Grace'], $db->fetchOne('SELECT first_name FROM users'));
		$record = $created->getInternalRecord();
		self::assertSame('Grace', $record->get('firstName'));
		self::assertFalse($record->has('givenName'));

		$session->update(['givenName' => 'Mary'], $schema)->identity(7);
		$session->flush();
		self::assertSame('Mary', $user->givenName);
		self::assertSame(['first_name' => 'Mary'], $db->fetchOne('SELECT first_name FROM users'));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("Unknown field or relation 'users.givenName'");
		$session->update(['givenName' => 'Eve'], $users)->identity(7);
		$session->flush();
	}

	public function testConflictingProjectionNamesCannotOverwriteEachOtherDuringCreate(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('owner', 'int');
		$items = $definitions->build()->getCollection('items');
		$schema = new RepresentationSchema($items, ['id', 'owner', 'legacyOwner' => 'owner']);
		$session = new Session(Database::sqliteMemory(), $items->getRegistry());
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("disagree on field 'owner'");
		$session->create(['id' => 8, 'owner' => 1, 'legacyOwner' => 2], $schema);
		$session->flush();
	}

	public function testHomonymousRegistriesDoNotShareRecords(): void
	{
		$first = $this->definitions()->getCollection('images');
		$second = $this->definitions()->getCollection('images');
		$store = new RecordStore();
		$row = ['newsId' => 9, 'imageId' => 16];
		$a = $store->ingest($first, $row + ['caption' => 'original']);
		$b = $store->ingest($second, $row + ['caption' => 'other']);
		self::assertNotSame($a, $b);
		self::assertSame('original', $a->get('caption'));
		self::assertSame($a, $store->find($first->getKey([9, 16])));
		self::assertSame($b, $store->find($second->getKey([9, 16])));
		self::assertTrue($a->getKey()->equals($b->getKey()));
		self::assertNotSame($a, $store->ingest($first, ['newsId' => 9, 'imageId' => '16']));
	}

	public function testForeignKeyCannotConfirmAnotherCollection(): void
	{
		$registry = $this->definitions();
		$this->expectException(InvalidArgumentException::class);
		new Record($registry->getCollection('images'), $registry->getCollection('copies')->getKey([9, 16]));
	}

	public function testRejectedIdentityChangePreservesIndexesAndValues(): void
	{
		$images = $this->definitions()->getCollection('images');
		$store = new RecordStore();
		$key = $images->getKey([9, 16]);
		$record = $store->identify($key);

		try {
			$store->ingest($images, ['imageId' => null], $record);
			self::fail('An incomplete update cannot erase a confirmed key.');
		} catch (LogicException $error) {
			self::assertStringContainsString('confirmed Key', $error->getMessage());
		}
		self::assertSame(16, $record->get('imageId'));
		self::assertSame($record, $store->find($key));
	}

	public function testBooleanRecordIdentitiesAreDistinctFromIntegers(): void
	{
		$images = $this->definitions()->getCollection('images');
		$key = $images->getKey([9, false]);
		self::assertFalse($key->getFieldValue('imageId'));
		$store = new RecordStore();
		$record = $store->identify($key);
		self::assertNotSame($record, $store->identify($images->getKey([9, 0])));
		self::assertSame($record, $store->find($key));
	}

	public function testSessionRejectsKeyFromAnotherRegistry(): void
	{
		$images = $this->definitions()->getCollection('images');
		$foreign = $this->definitions()->getCollection('images')->getKey([9, 16]);
		$this->expectException(InvalidArgumentException::class);
		(new Session(Database::sqliteMemory()))->identify($images, $foreign);
	}
}
