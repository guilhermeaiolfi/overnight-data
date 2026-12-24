<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Record\Record;
use ON\Data\ORM\Record\RecordStore;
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

	public function testSameKeyForFieldsColumnsAndRecordInDefinitionOrder(): void
	{
		$images = $this->definitions()->getCollection('images');
		$session = new Session(Database::sqliteMemory());
		$logical = $images->getKey(['imageId' => 16, 'newsId' => 9]);
		$record = $session->load($images, ['id' => 16, 'news_id' => 9]);
		$key = $record->key();
		self::assertTrue($logical->equals($key));
		self::assertSame($logical->getHash(), $key->getHash());
		self::assertSame(['newsId' => 9, 'imageId' => 16], $key->getValues());
		self::assertSame(['news_id' => 9, 'id' => 16], $key->getColumnValues());
		self::assertSame($key, $session->identify($images, $logical)->key());
		self::assertSame($key, $session->identify($images, ['id' => 16, 'news_id' => 9])->key());
	}

	public function testHomonymousRegistriesDoNotShareRecords(): void
	{
		$first = $this->definitions()->getCollection('images');
		$second = $this->definitions()->getCollection('images');
		$store = new RecordStore();
		$row = ['news_id' => 9, 'id' => 16];
		$a = $store->ingest($first, $row + ['caption' => 'original']);
		$b = $store->ingest($second, $row + ['caption' => 'other']);
		self::assertNotSame($a, $b);
		self::assertSame('original', $a->get('caption'));
		self::assertSame($a, $store->find($first->getKey([9, 16])));
		self::assertSame($b, $store->find($second->getKey([9, 16])));
		self::assertTrue($a->key()->equals($b->key()));
		self::assertNotSame($a, $store->ingest($first, ['news_id' => 9, 'id' => '16']));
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
			$store->ingest($images, ['id' => null], $record);
			self::fail('An incomplete update cannot erase a confirmed key.');
		} catch (LogicException $error) {
			self::assertStringContainsString('confirmed Key', $error->getMessage());
		}
		self::assertSame(16, $record->get('id'));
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
