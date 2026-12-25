<?php

declare(strict_types=1);

namespace Tests\ON\Data\Record;

use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Record\ReadBatch;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\RelationLoadKnowledge as Coverage;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AtomicRecordStoreTest extends TestCase
{
	public function testFindByKeepsCollectionOrderAcrossUpdatesAndRollback(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('owner', 'int');
		$items->field('name', 'string');
		$items = $definitions->build()->getCollection('items');
		$store = new RecordStore();
		$first = $store->ingest($items, ['id' => 2, 'owner' => 7]);
		$second = $store->ingest($items, ['id' => 1, 'owner' => 7]);
		$members = fn () => $store->findBy($items, ['owner'], [7]);
		self::assertSame([$first, $second], $members());

		$store->ingest($items, ['id' => 2, 'name' => 'updated']);
		self::assertSame([$first, $second], $members());
		$store->ingest($items, ['id' => 2, 'owner' => 8]);
		self::assertSame([$second], $members());
		$store->ingest($items, ['id' => 2, 'owner' => 7]);
		self::assertSame([$first, $second], $members());

		try {
			$store->atomic(static fn () => throw new RuntimeException('rollback'));
		} catch (RuntimeException $error) {
			self::assertSame('rollback', $error->getMessage());
		}
		self::assertSame([$first, $second], $members());

		$store->evict($first);
		$store->ingest($items, ['id' => 2], $first);
		self::assertSame([$second, $first], $members());
	}

	public function testReadMergesDifferentKeysForOneManagedRecordWithoutReconfirmingOldValues(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id')->unique('code');
		$items->field('id', 'int');
		$items->field('code', 'string');
		$items->field('label', 'string');
		$items = $definitions->build()->getCollection('items');
		$store = new RecordStore();
		$original = $store->ingest($items, ['id' => 1, 'code' => 'a', 'label' => 'old']);
		$batch = new ReadBatch($store);
		$slot = $batch->add($items, ['id' => 1]);
		self::assertSame($slot, $batch->add($items, ['code' => 'a', 'label' => 'new']));
		self::assertSame([$original], $batch->publish());
		self::assertSame('new', $original->get('label'));
	}

	public function testPartialFieldsCompleteAnAlternateKeyForTheNextObservation(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id')->unique(['tenant', 'code']);
		$items->field('id', 'int');
		$items->field('tenant', 'int');
		$items->field('code', 'string');
		$items->field('label', 'string');
		$items = $definitions->build()->getCollection('items');
		$store = new RecordStore();
		$batch = new ReadBatch($store);
		$slot = $batch->add($items, ['id' => 1, 'tenant' => 7]);
		self::assertSame($slot, $batch->add($items, ['id' => 1, 'code' => 'a']));
		self::assertSame($slot, $batch->add($items, ['tenant' => 7, 'code' => 'a', 'label' => 'merged']));
		$records = $batch->publish();
		self::assertCount(1, $records);
		self::assertSame('merged', $records[0]->get('label'));
	}

	public function testFullEmptySliceEvictsByAliasOfCompositePrimaryKey(): void
	{
		$definitions = new Definitions();
		$links = $definitions->collection('links')->primaryKey('postId', 'tagId');
		$links->field('postId', 'int')->column('post_id');
		$links->field('legacyPostId', 'int')->column('post_id');
		$links->field('tagId', 'int');
		$links = $definitions->build()->getCollection('links');
		$store = new RecordStore();
		$stale = $store->ingest($links, ['postId' => 1, 'tagId' => 11]);
		$other = $store->ingest($links, ['postId' => 2, 'tagId' => 11]);
		$batch = new ReadBatch($store);
		$batch->observe([
			'collection' => $links,
			'rows' => [],
			'slices' => [['fields' => ['legacyPostId'], 'values' => [1], 'coverage' => Coverage::Full]],
		]);
		$batch->publish();

		self::assertSame([], $store->findBy($links, ['postId'], [1]));
		self::assertSame(Coverage::Full, $store->coverage($links, ['postId'], [1]));
		self::assertSame([$other], $store->recordsOf($links));
		self::assertFalse($stale->isDeleted());
	}

	public function testFailedBatchRestoresReferencesIndexesOrderAndCoverage(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id')->unique('code');
		$items->field('id', 'int');
		$items->field('owner', 'int');
		$items->field('code', 'string');
		$items = $definitions->build()->getCollection('items');
		$store = new RecordStore();
		$first = $store->ingest($items, ['code' => 'a', 'owner' => 7]);
		$second = $store->ingest($items, ['code' => 'b', 'owner' => 7, 'id' => 2]);
		$external = new Record($items);
		$store->markCoverage($items, ['owner'], [7], Coverage::Full);
		$indexes = $store->indexedFieldsOf($items);
		$error = new RuntimeException('Later branch failed');

		try {
			$store->atomic(function () use ($store, $items, $first, $second, $external, $error): void {
				$store->ingest($items, ['id' => 1, 'owner' => 8], $first);
				$store->atomic(function () use ($store, $items, $first, $second, $external): void {
					$store->remove($first);
					$store->evict($second);
					$store->ingest($items, ['code' => 'a', 'id' => 3], $external);
					$store->invalidateCollection($items);
					$store->findBy($items, ['owner', 'id'], [8, 1]);
				});

				throw $error;
			});
		} catch (RuntimeException $caught) {
			self::assertSame($error, $caught);
		}

		self::assertFalse($first->isDeleted());
		self::assertFalse($first->hasKey());
		self::assertSame(7, $first->get('owner'));
		self::assertSame([], $external->fields());
		self::assertFalse($external->hasKey());
		self::assertSame([$first, $second], $store->recordsOf($items));
		self::assertSame($indexes, $store->indexedFieldsOf($items));
		self::assertSame([$first, $second], $store->findBy($items, ['owner'], [7]));
		self::assertSame(Coverage::Full, $store->coverage($items, ['owner'], [7]));
		self::assertSame($first, $store->findUnique($items, ['code'], ['a']));
		self::assertNull($store->find($items->getKey(3)));
		self::assertSame($first, $store->atomic(fn () => $store->ingest($items, ['code' => 'a', 'id' => 1])));
	}

	public function testCaughtInnerFailureRestoresOuterChangesOnly(): void
	{
		$definitions = new Definitions();
		$definitions->collection('items')->primaryKey('id')->field('id', 'int')->end()->field('name', 'string');
		$items = $definitions->build()->getCollection('items');
		$store = new RecordStore();
		$record = $store->atomic(function () use ($store, $items): Record {
			$row = $store->ingest($items, ['id' => 1, 'name' => 'outer']);

			try {
				$store->atomic(function () use ($store, $row): void {
					$store->remove($row);

					throw new RuntimeException('inner');
				});
			} catch (RuntimeException $error) {
				self::assertSame('inner', $error->getMessage());
			}

			return $row;
		});

		self::assertSame($record, $store->find($items->getKey(1)));
		self::assertFalse($record->isDeleted());
		self::assertSame('outer', $record->get('name'));
	}

	public function testRetryAfterNestedEvictionAndFailedObservationRestoresTheOriginalSlice(): void
	{
		$definitions = new Definitions();
		$definitions->collection('items')->primaryKey('id')->field('id', 'int')->end()->field('owner', 'int');
		$items = $definitions->build()->getCollection('items');
		$store = new RecordStore();
		$row = $store->ingest($items, ['id' => 1, 'owner' => 7]);
		$store->markCoverage($items, ['owner'], [7], Coverage::Full);
		$empty = new ReadBatch($store);
		$empty->observe(['collection' => $items, 'rows' => [], 'slices' => [
			['fields' => ['owner'], 'values' => [7], 'coverage' => Coverage::Full],
		]]);

		try {
			$store->atomic(function () use ($row, $store, $items, $empty): void {
				$store->identify($items->getKey(2));

				try {
					$store->atomic(function () use ($row, $store, $items): void {
						$store->evict($row);
						self::assertSame(Coverage::Unknown, $store->coverage($items, ['owner'], [7]));

						throw new RuntimeException('inner');
					});
				} catch (RuntimeException $error) {
					self::assertSame('inner', $error->getMessage());
				}
				self::assertSame(Coverage::Full, $store->coverage($items, ['owner'], [7]));
				$empty->publish();
				self::assertFalse($row->has('owner'));
				$store->markCoverage($items, ['owner'], [7], Coverage::Partial);
				$store->invalidateCollection($items);
				$store->markCoverage($items, ['owner'], [9], Coverage::Full);

				throw new RuntimeException('outer');
			});
		} catch (RuntimeException $error) {
			self::assertSame('outer', $error->getMessage());
		}
		self::assertSame([$row], $store->recordsOf($items));
		self::assertSame([$row], $store->findBy($items, ['owner'], [7]));
		self::assertSame(Coverage::Full, $store->coverage($items, ['owner'], [7]));
		self::assertSame(Coverage::Unknown, $store->coverage($items, ['owner'], [9]));
		$store->atomic(fn () => $empty->publish());
		self::assertFalse($row->has('owner'));
	}

	public function testNestedRetryKeepsTheFirstCheckpointOfEachScope(): void
	{
		$definitions = new Definitions();
		$definitions->collection('items')->primaryKey('id')->field('id', 'int')->end()->field('owner', 'int');
		$items = $definitions->build()->getCollection('items');
		$store = new RecordStore();
		$row = $store->ingest($items, ['id' => 1, 'owner' => 7]);
		$reference = $row->ref('owner');
		$store->markCoverage($items, ['owner'], [7], Coverage::Full);

		try {
			$store->atomic(function () use ($store, $items, $row): void {
				$store->ingest($items, ['id' => 1, 'owner' => 8]);
				$store->markCoverage($items, ['owner'], [7], Coverage::Partial);
				$retry = function () use ($store, $items): void {
					$store->ingest($items, ['id' => 1, 'owner' => 9]);
					$store->invalidateCollection($items);
					$store->markCoverage($items, ['owner'], [7], Coverage::Full);
					$store->identify($items->getKey(2));
				};

				try {
					$store->atomic(function () use ($retry): void {
						$retry();

						throw new RuntimeException('inner');
					});
				} catch (RuntimeException $error) {
					self::assertSame('inner', $error->getMessage());
				}
				self::assertSame([$row], $store->findBy($items, ['owner'], [8]));
				self::assertSame(Coverage::Partial, $store->coverage($items, ['owner'], [7]));
				self::assertNull($store->find($items->getKey(2)));

				$store->atomic($retry);
				self::assertSame(9, $row->get('owner'));
				$store->remove($row);

				throw new RuntimeException('outer');
			});
		} catch (RuntimeException $error) {
			self::assertSame('outer', $error->getMessage());
		}

		self::assertSame($reference->record, $store->find($items->getKey(1)));
		self::assertSame(7, $reference->record->get($reference->fieldName()));
		self::assertFalse($row->isDeleted());
		self::assertSame([$row], $store->recordsOf($items));
		self::assertSame([$row], $store->findBy($items, ['owner'], [7]));
		self::assertSame(Coverage::Full, $store->coverage($items, ['owner'], [7]));
	}

	public function testAtomicScopesCannotOverlapUnpublishedWrites(): void
	{
		$store = new RecordStore();
		$release = $store->isolateUnpublishedWrites(static fn () => null);

		try {
			$store->atomic(static fn () => self::fail('Unexpected publication'));
		} catch (LogicException $error) {
			self::assertStringContainsString('unpublished', $error->getMessage());
		} finally {
			$release();
		}

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('Cannot flush');
		$store->atomic(fn () => $store->isolateUnpublishedWrites(static fn () => null));
	}
}
