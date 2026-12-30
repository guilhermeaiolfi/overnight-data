<?php

declare(strict_types=1);

namespace Tests\ON\Data\Record;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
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

	public function testWithExtendsSliceAndRejectsDuplicatesAndInvalidArgs(): void
	{
		$items = $this->makeItems();
		$base = RecordSlice::fromMap($items, ['tenant' => 1]);
		$extended = $base->with('owner', 7);
		$extendedMap = $base->with(['code' => 'a', 'owner' => 7]);

		self::assertSame(['tenant' => 1], $base->getMap());
		self::assertSame(['owner' => 7, 'tenant' => 1], $extended->getMap());
		self::assertSame(['code' => 'a', 'owner' => 7, 'tenant' => 1], $extendedMap->getMap());

		foreach ([
			static fn () => $base->with('tenant', 2),
			static fn () => $base->with(['tenant' => 2]),
			static fn () => $base->with('owner'),
			static fn () => $base->with('owner', '=', 7),
			static fn () => $base->with(['owner' => 7], 7),
			static fn () => $base->with([]),
			static fn () => $base->with([0 => 7]),
			static fn () => $base->with('owner', []),
			static fn () => $base->with('note', null),
			static fn () => $base->with('missing', 1),
		] as $call) {
			try {
				$call();
				self::fail('Expected InvalidArgumentException.');
			} catch (InvalidArgumentException) {
				self::addToAssertionCount(1);
			}
		}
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

	public function testFindAndFindUniqueHandleKeysAndAmbiguity(): void
	{
		$items = $this->makeItems();
		$store = new RecordStore();
		$first = $store->ingest($items, ['tenant' => 1, 'id' => 10, 'owner' => 7, 'code' => 'a']);
		$second = $store->ingest($items, ['tenant' => 1, 'id' => 11, 'owner' => 7, 'code' => 'b']);

		self::assertSame($first, $store->find($items->getKey([1, 10])));
		self::assertSame($first, $store->query(new RecordSlice($items, ['id', 'tenant'], [10, 1]))->getOne());
		self::assertSame($second, $store->query(RecordSlice::fromMap($items, ['code' => 'b']))->getOne());
		self::assertSame([['code']], $store->getIndexedFields($items));

		self::assertSame($first, $store->findUnique($items, ['code' => 'a', 'extra' => 'ignored']));
		self::assertNull($store->findUnique($items, ['owner' => 7]));

		$this->expectException(RuntimeException::class);
		$store->findUnique($items, ['tenant' => 1, 'id' => 10, 'code' => 'b']);
	}

	public function testQueryingSecondarySliceBeforeIngestionStillSeedsDeclaredIndexes(): void
	{
		$items = $this->makeItems();
		$store = new RecordStore();

		self::assertSame([], $store->query($items)->where('owner', 7)->getAll());
		$store->ingest($items, ['tenant' => 1, 'id' => 1, 'owner' => 7, 'code' => 'a']);

		self::assertSame([['code'], ['owner']], $store->getIndexedFields($items));
	}

	public function testOnlyRememberedDeletionsPreserveCompleteSlices(): void
	{
		$items = $this->makeItems();
		$store = new RecordStore();
		$first = $store->ingest($items, ['tenant' => 1, 'id' => 1, 'owner' => 7, 'code' => 'a']);
		$second = $store->ingest($items, ['tenant' => 1, 'id' => 2, 'owner' => 8, 'code' => 'b']);
		$left = new RecordSlice($items, ['owner'], [7]);
		$right = new RecordSlice($items, ['owner'], [8]);
		$store->markCoverage($left, RelationCoverage::Full);
		$store->markCoverage($right, RelationCoverage::Full);

		$store->remove($first);
		self::assertFalse($store->isDeleted($first));
		self::assertNull($store->findUnique($items, ['code' => 'a']));
		self::assertTrue($store->query($left)->isEmpty());
		self::assertSame(RelationCoverage::Unknown, $store->query($left)->getCoverage());
		self::assertSame(RelationCoverage::Full, $store->query($right)->getCoverage());

		$store->remove($second, rememberDeletion: true);
		self::assertTrue($store->isDeleted($second));
		self::assertNull($store->findUnique($items, ['code' => 'b']));
		self::assertTrue($store->query($right)->isEmpty());
		self::assertSame(RelationCoverage::Full, $store->query($right)->getCoverage());
		self::assertTrue($store->query($items)->isEmpty());
	}

	public function testIngestRejectsDeletedTargetRecord(): void
	{
		$items = $this->makeItems();
		$store = new RecordStore();
		$record = $store->ingest($items, ['tenant' => 1, 'id' => 1, 'owner' => 7, 'code' => 'a']);
		$store->remove($record, rememberDeletion: true);

		$this->expectException(LogicException::class);
		$store->ingest($items, ['tenant' => 1, 'id' => 1, 'owner' => 8, 'code' => 'a'], $record);
	}
}
