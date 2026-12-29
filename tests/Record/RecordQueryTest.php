<?php

declare(strict_types=1);

namespace Tests\ON\Data\Record;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RecordQueryTest extends TestCase
{
	public function testCollectionQuerySupportsAllCountIsEmptyAndIteration(): void
	{
		$items = $this->createCollection();
		$store = new RecordStore();

		$empty = $store->collection($items);
		self::assertSame([], $empty->getAll());
		self::assertSame(0, $empty->count());
		self::assertTrue($empty->isEmpty());
		self::assertNull($empty->first());
		self::assertSame([], iterator_to_array($empty));

		$first = $store->ingest($items, ['tenant' => 1, 'id' => 10, 'code' => 'a', 'owner' => 7]);
		$second = $store->ingest($items, ['tenant' => 1, 'id' => 20, 'code' => 'b', 'owner' => 7]);

		$all = $store->collection($items);
		self::assertSame([$first, $second], $all->getAll());
		self::assertSame(2, $all->count());
		self::assertFalse($all->isEmpty());
		self::assertSame($first, $all->first());
		self::assertSame([$first, $second], iterator_to_array($all));
	}

	public function testWhereUsesUniqueIndexWithoutAddingSecondaryIndexAndHonorsKeyOrder(): void
	{
		$items = $this->createCollection();
		$store = new RecordStore();
		$first = $store->ingest($items, ['tenant' => 1, 'id' => 10, 'code' => 'a', 'owner' => 7]);
		$store->ingest($items, ['tenant' => 1, 'id' => 20, 'code' => 'b', 'owner' => 8]);

		$beforeIndexes = $store->getIndexedFields($items);

		// Single unique key lookup (code) and reversed composite primary key (id, tenant).
		self::assertSame($first, $store->collection($items)->where('code', 'a')->first());
		self::assertSame([$first], $store->collection($items)->where(['id' => 10, 'tenant' => 1])->getAll());
		self::assertSame($beforeIndexes, $store->getIndexedFields($items));

		// Secondary index builds lazily on first non-unique lookup and preserves insertion order.
		$third = $store->ingest($items, ['tenant' => 1, 'id' => 30, 'code' => 'c', 'owner' => 7]);
		self::assertSame([$first, $third], $store->collection($items)->where('owner', 7)->getAll());
		self::assertContains(['owner'], $store->getIndexedFields($items));
	}

	public function testWhereAndFilterSupportNonIndexableValuesAndChaining(): void
	{
		$items = $this->createCollection();
		$store = new RecordStore();
		$date = new DateTimeImmutable('2026-01-01T12:00:00Z');
		$first = $store->ingest($items, ['tenant' => 1, 'id' => 1, 'code' => 'a', 'owner' => 7, 'active' => true, 'note' => null, 'createdAt' => $date]);
		$second = $store->ingest($items, ['tenant' => 1, 'id' => 2, 'code' => 'b', 'owner' => 7, 'active' => false, 'note' => 'kept', 'createdAt' => $date]);

		self::assertSame([$first], $store->collection($items)->where('owner', 7)->where('note', null)->getAll());
		self::assertSame([$first], $store->collection($items)->where('active', true)->getAll());
		self::assertSame([$first, $second], $store->collection($items)->where('createdAt', new DateTimeImmutable('2026-01-01T12:00:00Z'))->getAll());

		$filtered = $store->collection($items)
			->where('owner', 7)
			->filter(static fn (Record $record): bool => $record->get('code') === 'b');
		self::assertSame([$second], $filtered->getAll());
		self::assertSame($second, $filtered->first());
		self::assertSame(1, $filtered->count());
		self::assertFalse($filtered->isEmpty());
	}

	public function testWhereRejectsValueArgumentWithFieldMap(): void
	{
		$items = $this->createCollection();
		$store = new RecordStore();

		$this->expectException(InvalidArgumentException::class);
		$store->collection($items)->where(['owner' => 7], 7);
	}

	public function testMatchUniqueMatchesAnyKeyRespectsFiltersAndRejectsAmbiguity(): void
	{
		$items = $this->createCollection();
		$store = new RecordStore();
		$first = $store->ingest($items, ['tenant' => 1, 'id' => 1, 'code' => 'a', 'owner' => 7]);
		$store->ingest($items, ['tenant' => 1, 'id' => 2, 'code' => 'b', 'owner' => 8]);

		self::assertSame($first, $store->collection($items)->matchUnique(['code' => 'a', 'extra' => 'ignored']));
		self::assertNull($store->collection($items)->where('owner', 99)->matchUnique(['code' => 'a']));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Ambiguous unique key match');
		$store->collection($items)->matchUnique(['tenant' => 1, 'id' => 1, 'code' => 'b']);
	}

	public function testGetCoverageReturnsSliceCoverageAndRejectsInvalidStates(): void
	{
		$items = $this->createCollection();
		$store = new RecordStore();
		$store->markCoverage($items, ['owner'], [7], RelationCoverage::Full);

		self::assertSame(RelationCoverage::Full, $store->collection($items)->where('owner', 7)->getCoverage());
		self::assertSame(RelationCoverage::Unknown, $store->collection($items)->where('owner', 8)->getCoverage());
		self::assertSame(RelationCoverage::Unknown, $store->collection($items)->where('note', null)->getCoverage());

		try {
			$store->collection($items)->getCoverage();
			self::fail('Expected getCoverage() without where() to fail.');
		} catch (LogicException $error) {
			self::assertStringContainsString('where()', $error->getMessage());
		}

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('filter()');
		$store->collection($items)->where('owner', 7)->filter(static fn (): bool => true)->getCoverage();
	}

	private function createCollection(): CollectionInterface
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('tenant', 'id');
		$items->field('tenant', 'int');
		$items->field('id', 'int');
		$items->field('code', 'string');
		$items->field('owner', 'int');
		$items->field('active', 'bool')->nullable(true);
		$items->field('note', 'string')->nullable(true);
		$items->field('createdAt', 'datetime')->nullable(true);
		$items->unique('code');

		return $definitions->build()->getCollection('items');
	}
}
