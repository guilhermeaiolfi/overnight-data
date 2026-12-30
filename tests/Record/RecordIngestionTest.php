<?php

declare(strict_types=1);

namespace Tests\ON\Data\Record;

use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;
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
		$items->field('tenant', 'int');
		$items->field('code', 'string')->column('item_code');
		$items->field('label', 'string');
		$items = $definitions->build()->getCollection('items');

		$store = new RecordStore();
		$first = $store->ingest($items, ['id' => 1, 'tenant' => 7, 'label' => 'initial']);
		$second = $store->ingest($items, ['id' => 2, 'tenant' => 7, 'code' => 'taken', 'label' => 'other']);

		try {
			$store->ingest($items, ['id' => 99, 'label' => 'changed'], $first);
			self::fail('Primary key mismatch must be rejected.');
		} catch (LogicException $error) {
			self::assertStringContainsString('confirmed Key', $error->getMessage());
		}
		self::assertSame(1, $first->get('id'));
		self::assertSame('initial', $first->get('label'));
		self::assertSame($first, $store->find($items->getKey(1)));
		self::assertNull($store->find($items->getKey(99)));

		// Completing a composite unique key that collides with another record leaves both untouched.
		try {
			$store->ingest($items, ['id' => 1, 'code' => 'taken', 'label' => 'should-not-apply']);
			self::fail('Composite unique key collision must be rejected.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('Unique key violation', $error->getMessage());
		}
		self::assertSame('initial', $first->get('label'));
		self::assertFalse($first->has('code'));
		self::assertSame($second, $store->query(new RecordSlice($items, ['tenant', 'code'], [7, 'taken']))->getOne());
		self::assertSame([$first, $second], $store->query(new RecordSlice($items, ['tenant'], [7]))->getAll());

		$result = $store->ingest($items, ['id' => 1, 'code' => 'free', 'label' => 'updated']);
		self::assertSame($first->getIdentity(), $result->getIdentity());
		self::assertSame('initial', $first->get('label'));
		self::assertSame('free', $result->get('code'));
		self::assertSame('updated', $result->get('label'));
		self::assertSame($result, $store->query(new RecordSlice($items, ['tenant', 'code'], [7, 'free']))->getOne());
	}

	public function testChangingPrimaryFieldsRejectsTheNewVersion(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('tenant', 'id');
		$items->field('tenant', 'int')->column('tenant_id');
		$items->field('id', 'int')->column('item_id');
		$items->field('name', 'string');
		$items = $definitions->build()->getCollection('items');

		$record = new Record($items, initialFields: ['tenant' => 3, 'id' => 10, 'name' => 'before']);
		self::assertTrue($record->hasKey());
		self::assertSame(['tenant' => 3, 'id' => 10], $record->getKey()?->getValues());
		self::assertSame(10, $record->get('id'));

		try {
			$record->withValues(['id' => 11, 'name' => 'after']);
			self::fail('Direct withValues must reject a primary key change.');
		} catch (LogicException $error) {
			self::assertStringContainsString('confirmed Key', $error->getMessage());
		}
		self::assertSame('before', $record->get('name'));
		self::assertSame(10, $record->get('id'));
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
		self::assertSame([$existing], $store->query($items)->getAll());
		self::assertNull($store->find($items->getKey(2)));
	}
}
