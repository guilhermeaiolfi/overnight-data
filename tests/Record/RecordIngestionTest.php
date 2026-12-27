<?php

declare(strict_types=1);

namespace Tests\ON\Data\Record;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RecordIngestionTest extends TestCase
{
	public function testRejectedCandidateLeavesRecordAndIndexesUnchanged(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')
			->primaryKey('id')
			->unique(['tenant', 'code']);
		$items->field('id', 'int')->column('item_id');
		$items->field('legacyId', 'int')->column('item_id');
		$items->field('tenant', 'int');
		$items->field('code', 'string')->column('item_code');
		$items->field('codeAlias', 'string')->column('item_code');
		$items->field('label', 'string');
		$items = $definitions->build()->getCollection('items');

		$store = new RecordStore();
		$first = $store->ingest($items, ['id' => 1, 'tenant' => 7, 'label' => 'initial']);
		$second = $store->ingest($items, ['id' => 2, 'tenant' => 7, 'code' => 'taken', 'label' => 'other']);

		// 1. Conflicting aliases reject before touching the record or indexes.
		try {
			$store->ingest($items, ['id' => 1, 'code' => 'a', 'codeAlias' => 'b', 'label' => 'bad']);
			self::fail('Conflicting aliases must be rejected.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Conflicting aliases', $error->getMessage());
		}
		self::assertSame('initial', $first->get('label'));
		self::assertFalse($first->has('code'));
		self::assertFalse($first->has('codeAlias'));

		// 2. Primary key change through an alias rejects before mutating any field.
		try {
			$store->ingest($items, ['legacyId' => 99, 'label' => 'changed'], $first);
			self::fail('Primary key alias mismatch must be rejected.');
		} catch (LogicException $error) {
			self::assertStringContainsString('confirmed Key', $error->getMessage());
		}
		self::assertSame(1, $first->get('id'));
		self::assertSame(1, $first->get('legacyId'));
		self::assertSame('initial', $first->get('label'));
		self::assertSame($first, $store->find($items->getKey(1)));
		self::assertNull($store->find($items->getKey(99)));

		// 3. Completing a composite unique key that collides with another record leaves both untouched.
		try {
			$store->ingest($items, ['id' => 1, 'codeAlias' => 'taken', 'label' => 'should-not-apply']);
			self::fail('Composite unique key collision must be rejected.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('Unique key violation', $error->getMessage());
		}
		self::assertSame('initial', $first->get('label'));
		self::assertFalse($first->has('code'));
		self::assertFalse($first->has('codeAlias'));
		self::assertSame($second, $store->findUnique($items, ['tenant', 'code'], [7, 'taken']));
		self::assertSame([$first, $second], $store->findBy($items, ['tenant'], [7]));

		// 4. Valid candidate installs expanded aliases and updates indexes in one step.
		$result = $store->ingest($items, ['legacyId' => 1, 'codeAlias' => 'free', 'label' => 'updated']);
		self::assertSame($first, $result);
		self::assertSame('free', $first->get('code'));
		self::assertSame('free', $first->get('codeAlias'));
		self::assertSame('updated', $first->get('label'));
		self::assertSame($first, $store->findUnique($items, ['tenant', 'code'], [7, 'free']));
	}

	public function testDirectConfirmValuesValidatesAndLeavesRecordUntouchedOnFailure(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('tenant', 'id');
		$items->field('tenant', 'int')->column('tenant_id');
		$items->field('id', 'int')->column('item_id');
		$items->field('legacyId', 'int')->column('item_id');
		$items->field('name', 'string');
		$items = $definitions->build()->getCollection('items');

		$record = new Record($items, initialFields: ['tenant' => 3, 'legacyId' => 10, 'name' => 'before']);
		self::assertTrue($record->hasKey());
		self::assertSame(['tenant' => 3, 'id' => 10], $record->primaryKeyMap());
		self::assertSame(10, $record->get('id'));
		self::assertSame(10, $record->get('legacyId'));

		try {
			$record->confirmValues(['legacyId' => 11, 'name' => 'after']);
			self::fail('Direct confirmValues must reject a primary key change via alias.');
		} catch (LogicException $error) {
			self::assertStringContainsString('confirmed Key', $error->getMessage());
		}
		self::assertSame('before', $record->get('name'));
		self::assertSame(10, $record->get('id'));
		self::assertSame(10, $record->get('legacyId'));

		try {
			$record->confirmValues(['id' => 10, 'legacyId' => 12, 'name' => 'after']);
			self::fail('Direct confirmValues must reject conflicting aliases.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Conflicting aliases', $error->getMessage());
		}
		self::assertSame('before', $record->get('name'));
	}

	public function testRejectedExternalTargetCandidateDoesNotMutateOrJoinStore(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id')->unique(['tenant', 'code']);
		$items->field('id', 'int');
		$items->field('tenant', 'int');
		$items->field('code', 'string');
		$items->field('label', 'string');
		$items = $definitions->build()->getCollection('items');

		$store = new RecordStore();
		$existing = $store->ingest($items, ['id' => 1, 'tenant' => 5, 'code' => 'dup']);
		$external = new Record($items, initialFields: ['tenant' => 5, 'label' => 'draft']);

		try {
			$store->ingest($items, ['id' => 2, 'code' => 'dup', 'label' => 'changed'], $external);
			self::fail('External target completing a colliding unique key must be rejected.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('Unique key violation', $error->getMessage());
		}

		self::assertFalse($external->hasKey());
		self::assertFalse($external->has('id'));
		self::assertFalse($external->has('code'));
		self::assertSame('draft', $external->get('label'));
		self::assertSame([$existing], $store->recordsOf($items));
		self::assertNull($store->find($items->getKey(2)));
	}
}
