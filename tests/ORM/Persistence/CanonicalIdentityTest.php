<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Database\Database;
use PHPUnit\Framework\TestCase;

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
		$key = $record->key();
		self::assertTrue($logical->equals($key));
		self::assertSame($logical->getHash(), $key->getHash());
		self::assertSame(['newsId' => 9, 'imageId' => 16], $key->getValues());
		self::assertSame($key, $session->identify($images, $logical)->key());
		self::assertSame($key, $session->identify($images, ['imageId' => 16, 'newsId' => 9])->key());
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
		self::assertSame(['itemId' => 7, 'id' => 'A'], $session->representations->trackedOf($dto)->fieldBaseline);
		$other = clone $dto;
		$session->adopt($other, $session->defaultSchemaFor($items), $items->getKey(7));
		self::assertSame($row, $session->representations->recordOf($other));
		self::assertSame(['itemId' => 7, 'id' => 'A'], $row->fields());
		self::assertSame(['itemId' => 7], $row->primaryKeyMap());
		self::assertSame('itemId', $row->ref('itemId')->fieldName());
		self::assertSame('A', $row->get('id'));
		self::assertSame($row, $session->records()->findUnique($items, ['id'], ['A']));
		self::assertSame($row, $session->records()->find($items->getKey(7)));
		self::assertFalse($row->has('external_code'));
		$session->update($dto);
		self::assertTrue($session->flush());
		self::assertSame(['n' => 1], $database->fetchOne('SELECT total_changes() AS n'));
		$dto->id = 'C';
		$session->update($dto);
		self::assertTrue($session->flush());
		self::assertSame(['id' => 7, 'external_code' => 'C'], $database->fetchOne('SELECT * FROM items'));
		self::assertSame('C', $row->get('id'));
		$created = $session->create(['itemId' => 8, 'id' => 'B'], $items);
		self::assertTrue($session->flush());
		self::assertSame(8, $created->internalRecord()->get('itemId'));
		self::assertSame('B', $created->internalRecord()->get('id'));
	}

	public function testAliasWritesReachGuardsAndPublishOneLogicalIdentity(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('itemId');
		$items->field('itemId', 'int')->column('id');
		$items->field('legacyId', 'int')->column('id');
		$items->field('owner', 'int')->column('owner_id');
		$items->field('legacyOwner', 'int')->column('owner_id');
		$items = $definitions->build()->getCollection('items');
		$command = Command::fromChangeSet(ChangeSet::create(new Record($items))->set('legacyOwner', 3));
		self::assertSame(3, $command->values->get('owner'));
		self::assertSame(3, $command->authorizedValues()['owner']);

		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, owner_id INTEGER)');
		$session = new Session($db, $items->getRegistry());
		$created = $session->create(['legacyId' => 7, 'owner' => 3, 'legacyOwner' => 3], $items);
		$session->flush();
		$row = $created->internalRecord();
		self::assertSame(7, $row->key()->getValue());
		$session->update(['legacyOwner' => 4], $items)->identity(7);
		$session->flush();
		self::assertSame(4, $row->get('owner'));
		self::assertSame(4, $row->get('legacyOwner'));
		self::assertSame(['id' => 7, 'owner_id' => 4], $db->fetchOne('SELECT * FROM items'));
	}

	public function testConflictingAliasesCannotOverwriteEachOtherDuringCreate(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('owner', 'int');
		$items->field('legacyOwner', 'int')->column('owner');
		$items = $definitions->build()->getCollection('items');
		$session = new Session(Database::sqliteMemory(), $items->getRegistry());
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Conflicting aliases');
		$session->create(['id' => 8, 'owner' => 1, 'legacyOwner' => 2], $items);
		$session->flush();
	}

	public function testSharedColumnAliasesStayConsistentAcrossPrimaryAndUniqueIndexes(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('itemId')->unique('sku');
		$items->field('legacyId', 'int')->column('id');
		$items->field('itemId', 'int')->column('id');
		$items->field('legacyCode', 'string')->column('code');
		$items->field('sku', 'string')->column('code');
		$items = $definitions->build()->getCollection('items');
		$session = new Session(Database::sqliteMemory());
		$row = $session->load($items, ['itemId' => 7, 'sku' => 'A']);
		$store = $session->records();
		self::assertSame(7, $row->key()->getValue());
		self::assertSame($row, $store->findUnique($items, ['legacyCode'], ['A']));
		self::assertSame($row, $store->ingest($items, ['legacyCode' => 'A']));
		$store->ingest($items, ['itemId' => 7, 'sku' => 'B']);
		self::assertSame('B', $row->get('legacyCode'));
		self::assertNull($store->findUnique($items, ['sku'], ['A']));
		self::assertSame($row, $store->findUnique($items, ['sku'], ['B']));
		$this->expectException(InvalidArgumentException::class);
		$store->ingest($items, ['sku' => 'C', 'legacyCode' => 'B']);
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
		self::assertTrue($a->key()->equals($b->key()));
		self::assertNotSame($a, $store->ingest($first, ['newsId' => 9, 'imageId' => '16']));
	}

	public function testForeignKeyCannotConfirmAnotherCollection(): void
	{
		$registry = $this->definitions();
		$record = new Record($registry->getCollection('images'));
		$this->expectException(InvalidArgumentException::class);
		$record->confirmKey($registry->getCollection('copies')->getKey([9, 16]));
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

	public function testCollectionSupportsBooleansWithoutCoercingThemIntoRecordIdentities(): void
	{
		$images = $this->definitions()->getCollection('images');
		$key = $images->getKey([9, false]);
		self::assertFalse($key->getFieldValue('imageId'));
		$this->expectException(InvalidArgumentException::class);
		(new RecordStore())->identify($key);
	}

	public function testSessionRejectsKeyFromAnotherRegistry(): void
	{
		$images = $this->definitions()->getCollection('images');
		$foreign = $this->definitions()->getCollection('images')->getKey([9, 16]);
		$this->expectException(InvalidArgumentException::class);
		(new Session(Database::sqliteMemory()))->identify($images, $foreign);
	}
}
