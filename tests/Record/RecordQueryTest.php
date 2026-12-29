<?php

declare(strict_types=1);

namespace Tests\ON\Data\Record;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Record\RecordQuery;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use PHPUnit\Framework\TestCase;

final class RecordQueryTest extends TestCase
{
	private function makeItems(): CollectionInterface
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')
			->primaryKey('tenant', 'id')
			->unique('code');
		$items->field('tenant', 'int');
		$items->field('id', 'int');
		$items->field('owner', 'int');
		$items->field('code', 'string');
		$items->field('note', 'string')->nullable(true);

		return $definitions->build()->getCollection('items');
	}

	public function testCollectionAndSliceQueriesSupportInspectionAndSequentialIteration(): void
	{
		$items = $this->makeItems();
		$store = new RecordStore();
		$empty = $store->query($items);
		self::assertInstanceOf(RecordQuery::class, $empty);
		self::assertTrue($empty->isEmpty());
		self::assertCount(0, $empty);
		self::assertNull($empty->getOne());
		self::assertSame([], $empty->getAll());

		$first = $store->ingest($items, ['tenant' => 1, 'id' => 10, 'owner' => 7, 'code' => 'a', 'note' => null]);
		$second = $store->ingest($items, ['tenant' => 1, 'id' => 11, 'owner' => 7, 'code' => 'b', 'note' => 'keep']);
		$third = $store->ingest($items, ['tenant' => 2, 'id' => 12, 'owner' => 8, 'code' => 'c', 'note' => 'keep']);

		// Query is a live view: records ingested after construction are visible.
		self::assertFalse($empty->isEmpty());
		self::assertCount(3, $empty);
		self::assertSame($first, $empty->getOne());
		self::assertSame([0 => $first, 1 => $second, 2 => $third], iterator_to_array($empty, true));

		$ownerSeven = $store->query($items)->where('owner', 7);
		self::assertFalse($ownerSeven->isEmpty());
		self::assertCount(2, $ownerSeven);
		self::assertSame($first, $ownerSeven->getOne());
		self::assertSame([$first, $second], $ownerSeven->getAll());
		self::assertSame([0 => $first, 1 => $second], iterator_to_array($ownerSeven, true));

		self::assertSame([$third], $store->query(RecordSlice::fromMap($items, ['owner' => 8]))->getAll());
	}

	public function testIntermediateWhereCallsDoNotCreateIndexesAndUniqueKeysSkipSecondaryIndexes(): void
	{
		$items = $this->makeItems();
		$store = new RecordStore();
		$first = $store->ingest($items, ['tenant' => 1, 'id' => 10, 'owner' => 7, 'code' => 'a']);

		$base = $store->query($items)->where('owner', 7);
		self::assertSame([['code']], $store->getIndexedFields($items));

		$combined = $base->where('tenant', 1);
		self::assertSame([['code']], $store->getIndexedFields($items));

		self::assertSame([$first], $combined->getAll());
		self::assertSame([['code'], ['owner', 'tenant']], $store->getIndexedFields($items));

		// Unique key queries use uniqueIndexes directly without creating secondary indexes.
		self::assertSame($first, $store->query($items)->where('code', 'a')->getOne());
		self::assertSame($first, $store->query($items)->where(['id' => 10, 'tenant' => 1])->getOne());
		self::assertSame([['code'], ['owner', 'tenant']], $store->getIndexedFields($items));
	}

	public function testFilterWorksStandaloneAndWithWhereAndAlwaysReportsUnknownCoverage(): void
	{
		$items = $this->makeItems();
		$store = new RecordStore();
		$first = $store->ingest($items, ['tenant' => 1, 'id' => 10, 'owner' => 7, 'code' => 'a', 'note' => null]);
		$second = $store->ingest($items, ['tenant' => 1, 'id' => 11, 'owner' => 7, 'code' => 'b', 'note' => 'keep']);
		$third = $store->ingest($items, ['tenant' => 1, 'id' => 12, 'owner' => 8, 'code' => 'c', 'note' => 'keep']);
		$store->markCoverage(RecordSlice::fromMap($items, ['owner' => 7]), RelationCoverage::Full);

		$standalone = $store->query($items)->filter(static fn ($record): bool => $record->get('note') === 'keep');
		self::assertSame([$second, $third], $standalone->getAll());
		self::assertSame($second, $standalone->getOne());
		self::assertCount(2, $standalone);
		self::assertFalse($standalone->isEmpty());
		self::assertSame([0 => $second, 1 => $third], iterator_to_array($standalone, true));
		self::assertSame(RelationCoverage::Unknown, $standalone->getCoverage());

		$ownerSeven = $store->query($items)->where('owner', 7);
		$filtered = $ownerSeven->filter(static fn ($record): bool => $record->get('note') === null);
		self::assertSame([$first], $filtered->getAll());
		self::assertSame([$first, $second], $ownerSeven->getAll());
		self::assertSame(RelationCoverage::Full, $ownerSeven->getCoverage());
		self::assertSame(RelationCoverage::Unknown, $filtered->getCoverage());
		self::assertSame(RelationCoverage::Unknown, $store->query($items)->getCoverage());
	}

	public function testCoverageMatchesRegardlessOfCompositeFieldOrder(): void
	{
		$items = $this->makeItems();
		$store = new RecordStore();
		$store->ingest($items, ['tenant' => 7, 'id' => 1, 'owner' => 7, 'code' => 'a']);
		$store->markCoverage(new RecordSlice($items, ['tenant', 'owner'], [7, 7]), RelationCoverage::Full);

		self::assertSame(
			RelationCoverage::Full,
			$store->query($items)->where(['owner' => 7, 'tenant' => 7])->getCoverage(),
		);
		self::assertSame(
			RelationCoverage::Unknown,
			$store->query($items)->where('owner', 8)->where('tenant', 7)->getCoverage(),
		);
	}

	public function testWhereRejectsInvalidArgumentsDuplicatesAndNonScalars(): void
	{
		$items = $this->makeItems();
		$store = new RecordStore();
		$query = $store->query($items);

		foreach ([
			static fn () => $query->where('owner', '=', 7),
			static fn () => $query->where('owner'),
			static fn () => $query->where(['owner' => 7], 7),
			static fn () => $query->where([]),
			static fn () => $query->where('owner', true),
			static fn () => $query->where('note', null),
			static fn () => $query->where('missing', 1),
			static fn () => $query->where('owner', 7)->where('owner', 8),
			static fn () => $query->where('owner', 7)->where(['owner' => 7]),
		] as $call) {
			try {
				$call();
				self::fail('Expected InvalidArgumentException.');
			} catch (InvalidArgumentException) {
				self::addToAssertionCount(1);
			}
		}
	}
}
