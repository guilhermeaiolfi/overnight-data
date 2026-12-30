<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\State;

use ON\Data\Definition\Definitions;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RecordStore;
use OutOfBoundsException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RecordStoreTest extends TestCase
{
	public function testPartialRowsReuseCanonicalIdentityAndDistinguishNullFromOmission(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id')->unique('email');
		$users->field('id', 'int');
		$users->field('email', 'string');
		$users->field('name', 'string');
		$users->field('nickname', 'string');
		$users = $definitions->build()->getCollection('users');

		$store = new RecordStore();
		$record = $store->ingest($users, ['email' => 'ada@example.test', 'nickname' => null]);
		self::assertFalse($record->hasKey());
		self::assertTrue($record->has('nickname'));
		self::assertNull($record->get('nickname'));
		self::assertFalse($record->has('name'));

		try {
			$record->get('name');
			self::fail('Reading an unloaded field must fail.');
		} catch (OutOfBoundsException $error) {
			self::assertStringContainsString('users.name', $error->getMessage());
		}

		self::assertTrue($store->query($users)->isEmpty());
		$record = $store->ingest($users, ['id' => 1, 'email' => 'ada@example.test', 'name' => 'Ada'], $record);
		$key = $users->getKey(1);
		self::assertSame($record, $store->identify($key));
		self::assertSame($record, $store->find($key));
		self::assertSame([$record], $store->query($users)->getAll());
		self::assertSame(['email' => 'ada@example.test', 'nickname' => null, 'id' => 1, 'name' => 'Ada'], $record->getFields());

		$store->remove($record, rememberDeletion: true);
		self::assertSame($record, $store->getCurrent($record));
		self::assertTrue($store->isDeleted($record));
		self::assertNull($store->find($key));
		self::assertNull($store->query(new RecordSlice($users, ['email'], ['ada@example.test']))->getOne());
		self::assertSame([], $store->query($users)->getAll());
	}

	public function testConflictingUniqueKeysLeaveBothConfirmedRowsIntact(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id')->unique('email');
		$users->field('id', 'int');
		$users->field('email', 'string');
		$users = $definitions->build()->getCollection('users');

		$store = new RecordStore();
		$ada = $store->ingest($users, ['id' => 1, 'email' => 'ada@example.test']);
		$grace = $store->ingest($users, ['id' => 2, 'email' => 'grace@example.test']);

		try {
			$store->ingest($users, ['id' => 1, 'email' => 'grace@example.test']);
			self::fail('A row cannot refer to two managed identities.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('Ambiguous unique key match', $error->getMessage());
		}

		self::assertSame($ada, $store->find($users->getKey(1)));
		self::assertSame($grace, $store->find($users->getKey(2)));
		self::assertSame('ada@example.test', $ada->get('email'));
		self::assertSame('grace@example.test', $grace->get('email'));
	}
}
