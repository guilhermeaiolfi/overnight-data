<?php

declare(strict_types=1);

namespace Tests\ON\Data\Record;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Record\RecordSet;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RecordSliceTest extends TestCase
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
		$items->field('createdAt', 'datetime')->nullable(true);

		return $definitions->build()->getCollection('items');
	}

	public function testCanonicalizesFieldOrderAndMatchesStrictly(): void
	{
		$items = $this->makeItems();
		$a = new RecordSlice($items, ['tenant', 'owner'], [1, 7]);
		$b = RecordSlice::fromMap($items, ['owner' => 7, 'tenant' => 1]);

		self::assertSame($items, $a->getCollection());
		self::assertSame(['owner', 'tenant'], $a->getFields());
		self::assertSame([7, 1], $a->getValues());
		self::assertSame(['owner' => 7, 'tenant' => 1], $a->getMap());
		self::assertTrue($a->equals($b));

		self::assertTrue($a->matches(['tenant' => 1, 'owner' => 7, 'extra' => 'ok']));
		self::assertFalse($a->matches(['tenant' => '1', 'owner' => 7]));
		self::assertFalse($a->matches(['tenant' => 1]));
		self::assertFalse($a->matches(['tenant' => 1, 'owner' => null]));
	}

	public function testRejectsInvalidSliceDefinitions(): void
	{
		$items = $this->makeItems();

		foreach ([
			static fn () => new RecordSlice($items, [], []),
			static fn () => new RecordSlice($items, ['owner'], [1, 2]),
			static fn () => new RecordSlice($items, ['owner', 'owner'], [1, 2]),
			static fn () => new RecordSlice($items, ['missing'], [1]),
			static fn () => new RecordSlice($items, ['note'], [null]),
			static fn () => new RecordSlice($items, ['createdAt'], [new DateTimeImmutable('2026-01-01T00:00:00Z')]),
			static fn () => RecordSlice::fromMap($items, []),
			static fn () => RecordSlice::fromMap($items, [0 => 1]),
		] as $factory) {
			try {
				$factory();
				self::fail('Expected InvalidArgumentException.');
			} catch (InvalidArgumentException) {
				self::addToAssertionCount(1);
			}
		}
	}

	public function testRecordSetSupportsInspectionIterationAndFiltering(): void
	{
		$items = $this->makeItems();
		$store = new RecordStore();
		$first = $store->ingest($items, ['tenant' => 1, 'id' => 10, 'owner' => 7, 'code' => 'a', 'note' => null]);
		$second = $store->ingest($items, ['tenant' => 1, 'id' => 11, 'owner' => 7, 'code' => 'b', 'note' => 'keep']);
		$third = $store->ingest($items, ['tenant' => 1, 'id' => 12, 'owner' => 8, 'code' => 'c', 'note' => 'keep']);

		$empty = $store->getRecords(RecordSlice::fromMap($items, ['owner' => 99]));
		self::assertInstanceOf(RecordSet::class, $empty);
		self::assertTrue($empty->isEmpty());
		self::assertCount(0, $empty);
		self::assertNull($empty->getFirst());
		self::assertSame([], $empty->getAll());

		$ownerSeven = $store->getRecords(RecordSlice::fromMap($items, ['owner' => 7]));
		self::assertFalse($ownerSeven->isEmpty());
		self::assertCount(2, $ownerSeven);
		self::assertSame($first, $ownerSeven->getFirst());
		self::assertSame([$first, $second], $ownerSeven->getAll());
		self::assertSame([$first, $second], iterator_to_array($ownerSeven, false));

		$filtered = $ownerSeven->filter(static fn ($record): bool => $record->get('note') === 'keep');
		self::assertSame([$second], $filtered->getAll());
		self::assertSame([$first, $second], $ownerSeven->getAll());
		self::assertSame([$first, $second, $third], $store->getRecords($items)->getAll());
	}

	public function testFindAndMatchIdentitySupportReversedCompositeUniqueKeys(): void
	{
		$items = $this->makeItems();
		$store = new RecordStore();
		$first = $store->ingest($items, ['tenant' => 1, 'id' => 10, 'owner' => 7, 'code' => 'a']);
		$second = $store->ingest($items, ['tenant' => 1, 'id' => 11, 'owner' => 7, 'code' => 'b']);

		self::assertSame($first, $store->find($items->getKey([1, 10])));
		self::assertSame($first, $store->find(new RecordSlice($items, ['id', 'tenant'], [10, 1])));
		self::assertSame($second, $store->find(RecordSlice::fromMap($items, ['code' => 'b'])));
		self::assertSame([['code']], $store->getIndexedFields($items));

		self::assertSame($first, $store->matchIdentity($items, ['code' => 'a', 'extra' => 'ignored']));
		self::assertNull($store->matchIdentity($items, ['owner' => 7]));

		try {
			$store->find(RecordSlice::fromMap($items, ['owner' => 7]));
			self::fail('Expected InvalidArgumentException for non-unique slice.');
		} catch (InvalidArgumentException) {
			self::addToAssertionCount(1);
		}

		$this->expectException(RuntimeException::class);
		$store->matchIdentity($items, ['tenant' => 1, 'id' => 10, 'code' => 'b']);
	}

	public function testCoverageMatchesRegardlessOfCompositeFieldOrder(): void
	{
		$items = $this->makeItems();
		$store = new RecordStore();
		$store->ingest($items, ['tenant' => 7, 'id' => 1, 'owner' => 7, 'code' => 'a']);

		$store->markCoverage(new RecordSlice($items, ['tenant', 'owner'], [7, 7]), RelationCoverage::Full);

		self::assertSame(
			RelationCoverage::Full,
			$store->getCoverage(RecordSlice::fromMap($items, ['owner' => 7, 'tenant' => 7])),
		);
		self::assertSame(
			RelationCoverage::Unknown,
			$store->getCoverage(RecordSlice::fromMap($items, ['owner' => 8, 'tenant' => 7])),
		);
	}

	public function testQueryingSecondarySliceBeforeIngestionStillSeedsDeclaredIndexes(): void
	{
		$items = $this->makeItems();
		$store = new RecordStore();

		self::assertSame([], $store->getRecords(RecordSlice::fromMap($items, ['owner' => 7]))->getAll());
		$store->ingest($items, ['tenant' => 1, 'id' => 1, 'owner' => 7, 'code' => 'a']);

		self::assertSame([['code'], ['owner']], $store->getIndexedFields($items));
	}

	public function testIngestRejectsDeletedTargetRecord(): void
	{
		$items = $this->makeItems();
		$store = new RecordStore();
		$record = $store->ingest($items, ['tenant' => 1, 'id' => 1, 'owner' => 7, 'code' => 'a']);
		$store->remove($record);

		$this->expectException(LogicException::class);
		$store->ingest($items, ['tenant' => 1, 'id' => 1, 'owner' => 8, 'code' => 'a'], $record);
	}
}
