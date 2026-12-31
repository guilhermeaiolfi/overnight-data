<?php

declare(strict_types=1);

namespace Tests\ON\Data\Record;

use ArgumentCountError;
use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage as Coverage;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class AtomicRecordStoreTest extends TestCase
{
	public function testRecordHasAndGetRejectExtraContextArgument(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('name', 'string');
		$collection = $definitions->build()->getCollection('items');

		$record = new Record($collection, initialFields: ['id' => 1, 'name' => 'Alpha']);
		self::assertTrue($record->has('name'));
		self::assertSame('Alpha', $record->get('name'));

		$context = new stdClass();
		foreach ([
			static fn () => $record->has('name', $context),
			static fn () => $record->get('name', $context),
		] as $call) {
			try {
				$call();
				self::fail('Expected ArgumentCountError for extra context argument.');
			} catch (ArgumentCountError) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testIsolatedChangesAreDiscardedOrPublishedTogether(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id')->unique('code');
		$items->field('id', 'int');
		$items->field('owner', 'int');
		$items->field('code', 'string');
		$items = $definitions->build()->getCollection('items');
		$store = new RecordStore();
		$first = $store->ingest($items, ['id' => 1, 'owner' => 8, 'code' => 'a']);
		$second = $store->ingest($items, ['id' => 2, 'owner' => 7, 'code' => 'b']);
		$slice = new RecordSlice($items, ['owner'], [7]);
		$store->markCoverage($slice, Coverage::Full);
		$members = $store->query($slice);

		$change = static function (RecordStore $working) use ($store, $items, $first, $second, $slice, $members): Record {
			$next = $working->ingest($items, ['id' => 1, 'owner' => 7, 'code' => 'c']);
			self::assertSame([$next, $second], $working->query($slice)->getAll());
			self::assertSame($next, $working->findUnique($items, ['code' => 'c']));
			self::assertNull($working->findUnique($items, ['code' => 'a']));
			$working->remove($second, rememberDeletion: true);
			$working->markCoverage($slice, Coverage::Partial);
			self::assertTrue($working->isDeleted($second));
			self::assertFalse($store->isDeleted($second));
			$reference = $second->ref('code');
			self::assertSame($reference, $reference->resolve(store: $working));
			self::assertSame('b', $reference->resolve(store: $store));
			self::assertSame([$next], $working->query($slice)->getAll());
			self::assertSame($first, $store->findUnique($items, ['code' => 'a']));
			self::assertSame([$second], $members->getAll());
			self::assertSame(Coverage::Full, $members->getCoverage());

			return $next;
		};

		try {
			$store->transaction(static function (RecordStore $working) use ($change): void {
				$change($working);

				throw new RuntimeException('rollback');
			});
			self::fail('Expected rollback.');
		} catch (RuntimeException $error) {
			self::assertSame('rollback', $error->getMessage());
		}
		self::assertFalse($store->isDeleted($second));
		self::assertSame($second, $store->getCurrent($second));
		self::assertNull($store->findUnique($items, ['code' => 'c']));
		self::assertSame([$first, $second], $store->query($items)->getAll());

		$published = $store->transaction($change);
		self::assertSame($published, $store->getCurrent($first));
		self::assertSame($published, $store->findUnique($items, ['code' => 'c']));
		self::assertTrue($store->isDeleted($second));
		self::assertSame([$published], $members->getAll());
		self::assertSame(Coverage::Partial, $members->getCoverage());
		self::assertSame('a', $first->get('code'));
	}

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
		$members = fn () => $store->query(new RecordSlice($items, ['owner'], [7]))->getAll();
		self::assertSame([$first, $second], $members());

		$first = $store->ingest($items, ['id' => 2, 'name' => 'updated']);
		self::assertSame([$first, $second], $members());
		$store->ingest($items, ['id' => 2, 'owner' => 8]);
		self::assertSame([$second], $members());
		$first = $store->ingest($items, ['id' => 2, 'owner' => 7]);
		self::assertSame([$first, $second], $members());

		try {
			$store->atomic(static fn () => throw new RuntimeException('rollback'));
		} catch (RuntimeException $error) {
			self::assertSame('rollback', $error->getMessage());
		}
		self::assertSame([$first, $second], $members());

		$store->remove($first);
		$store->ingest($items, ['id' => 2], $first);
		self::assertSame([$second, $first], $members());
	}

	public function testIngestionMergesDifferentKeysForOneManagedRecord(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id')->unique('code');
		$items->field('id', 'int');
		$items->field('code', 'string');
		$items->field('label', 'string');
		$items = $definitions->build()->getCollection('items');
		$store = new RecordStore();
		$original = $store->ingest($items, ['id' => 1, 'code' => 'a', 'label' => 'old']);
		$record = $store->ingest($items, ['id' => 1]);
		$updated = $store->ingest($items, ['code' => 'a', 'label' => 'new']);
		self::assertSame($original, $record);
		self::assertSame('old', $original->get('label'));
		self::assertSame('new', $updated->get('label'));
		self::assertSame($updated, $store->find($original->getKey()));
	}

	public function testPartialFieldsCompleteAnAlternateKeyForTheNextIngestion(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id')->unique(['tenant', 'code']);
		$items->field('id', 'int');
		$items->field('tenant', 'int');
		$items->field('code', 'string');
		$items->field('label', 'string');
		$items = $definitions->build()->getCollection('items');
		$store = new RecordStore();
		$record = $store->ingest($items, ['id' => 1, 'tenant' => 7]);
		$store->ingest($items, ['id' => 1, 'code' => 'a']);
		$merged = $store->ingest($items, ['tenant' => 7, 'code' => 'a', 'label' => 'merged']);
		self::assertSame($merged, $store->find($record->getKey()));
		$records = $store->query($items)->getAll();
		self::assertCount(1, $records);
		self::assertSame('merged', $records[0]->get('label'));
	}

	public function testFullEmptySliceEvictsByPartOfCompositePrimaryKey(): void
	{
		$definitions = new Definitions();
		$links = $definitions->collection('links')->primaryKey('postId', 'tagId');
		$links->field('postId', 'int')->column('post_id');
		$links->field('tagId', 'int');
		$links = $definitions->build()->getCollection('links');
		$store = new RecordStore();
		$stale = $store->ingest($links, ['postId' => 1, 'tagId' => 11]);
		$other = $store->ingest($links, ['postId' => 2, 'tagId' => 11]);
		$store->reconcileRead(new RecordSlice($links, ['postId'], [1]), Coverage::Full, []);

		self::assertSame([], $store->query(new RecordSlice($links, ['postId'], [1]))->getAll());
		self::assertSame(Coverage::Full, $store->query(new RecordSlice($links, ['postId'], [1]))->getCoverage());
		self::assertSame([$other], $store->query($links)->getAll());
		self::assertFalse($store->isDeleted($stale));
		self::assertSame(11, $stale->ref('tagId')->resolve(store: $store));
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
		$first = $store->ingest($items, ['id' => 1, 'code' => 'a', 'owner' => 7]);
		$second = $store->ingest($items, ['code' => 'b', 'owner' => 7, 'id' => 2]);
		$external = new Record($items);
		$store->markCoverage(new RecordSlice($items, ['owner'], [7]), Coverage::Full);
		$indexes = $store->getIndexedFields($items);
		$error = new RuntimeException('Later branch failed');

		try {
			$store->atomic(function () use ($store, $items, $first, $second, $external, $error): void {
				$store->ingest($items, ['id' => 1, 'owner' => 8], $first);
				$store->atomic(function () use ($store, $items, $first, $second, $external): void {
					$store->remove($first, rememberDeletion: true);
					$store->remove($second);
					$store->ingest($items, ['code' => 'a', 'id' => 3], $external);
					$store->invalidateCollection($items);
					$store->query(new RecordSlice($items, ['owner', 'id'], [8, 1]))->getAll();
				});

				throw $error;
			});
		} catch (RuntimeException $caught) {
			self::assertSame($error, $caught);
		}

		self::assertFalse($store->isDeleted($first));
		self::assertTrue($first->hasKey());
		self::assertSame(7, $first->get('owner'));
		self::assertSame([], $external->getFields());
		self::assertFalse($external->hasKey());
		self::assertSame([$first, $second], $store->query($items)->getAll());
		self::assertSame($indexes, $store->getIndexedFields($items));
		self::assertSame([$first, $second], $store->query(new RecordSlice($items, ['owner'], [7]))->getAll());
		self::assertSame(Coverage::Full, $store->query(new RecordSlice($items, ['owner'], [7]))->getCoverage());
		self::assertSame($first, $store->query(new RecordSlice($items, ['code'], ['a']))->getOne());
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
					$store->remove($row, rememberDeletion: true);

					throw new RuntimeException('inner');
				});
			} catch (RuntimeException $error) {
				self::assertSame('inner', $error->getMessage());
			}

			return $row;
		});

		self::assertSame($record, $store->find($items->getKey(1)));
		self::assertFalse($store->isDeleted($record));
		self::assertSame('outer', $record->get('name'));
	}

	public function testRetryAfterNestedEvictionAndFailedObservationRestoresTheOriginalSlice(): void
	{
		$definitions = new Definitions();
		$definitions->collection('items')->primaryKey('id')->field('id', 'int')->end()->field('owner', 'int');
		$items = $definitions->build()->getCollection('items');
		$store = new RecordStore();
		$row = $store->ingest($items, ['id' => 1, 'owner' => 7]);
		$store->markCoverage(new RecordSlice($items, ['owner'], [7]), Coverage::Full);
		$empty = static fn () => $store->reconcileRead(new RecordSlice($items, ['owner'], [7]), Coverage::Full, []);

		try {
			$store->atomic(function () use ($row, $store, $items, $empty): void {
				$store->identify($items->getKey(2));

				try {
					$store->atomic(function () use ($row, $store, $items): void {
						$store->remove($row);
						self::assertSame(Coverage::Unknown, $store->query(new RecordSlice($items, ['owner'], [7]))->getCoverage());

						throw new RuntimeException('inner');
					});
				} catch (RuntimeException $error) {
					self::assertSame('inner', $error->getMessage());
				}
				self::assertSame(Coverage::Full, $store->query(new RecordSlice($items, ['owner'], [7]))->getCoverage());
				$empty();
				self::assertFalse($store->getCurrent($row)->has('owner'));
				$store->markCoverage(new RecordSlice($items, ['owner'], [7]), Coverage::Partial);
				$store->invalidateCollection($items);
				$store->markCoverage(new RecordSlice($items, ['owner'], [9]), Coverage::Full);

				throw new RuntimeException('outer');
			});
		} catch (RuntimeException $error) {
			self::assertSame('outer', $error->getMessage());
		}
		self::assertSame([$row], $store->query($items)->getAll());
		self::assertSame([$row], $store->query(new RecordSlice($items, ['owner'], [7]))->getAll());
		self::assertSame(Coverage::Full, $store->query(new RecordSlice($items, ['owner'], [7]))->getCoverage());
		self::assertSame(Coverage::Unknown, $store->query(new RecordSlice($items, ['owner'], [9]))->getCoverage());
		$store->atomic(fn () => $empty());
		self::assertFalse($store->getCurrent($row)->has('owner'));
	}

	public function testNestedRetryKeepsTheFirstCheckpointOfEachScope(): void
	{
		$definitions = new Definitions();
		$definitions->collection('items')->primaryKey('id')->field('id', 'int')->end()->field('owner', 'int');
		$items = $definitions->build()->getCollection('items');
		$store = new RecordStore();
		$row = $store->ingest($items, ['id' => 1, 'owner' => 7]);
		$reference = $row->ref('owner');
		$store->markCoverage(new RecordSlice($items, ['owner'], [7]), Coverage::Full);

		try {
			$store->atomic(function () use ($store, $items, $row): void {
				$row = $store->ingest($items, ['id' => 1, 'owner' => 8]);
				$store->markCoverage(new RecordSlice($items, ['owner'], [7]), Coverage::Partial);
				$retry = function () use ($store, $items): void {
					$store->ingest($items, ['id' => 1, 'owner' => 9]);
					$store->invalidateCollection($items);
					$store->markCoverage(new RecordSlice($items, ['owner'], [7]), Coverage::Full);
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
				self::assertSame([$row], $store->query(new RecordSlice($items, ['owner'], [8]))->getAll());
				self::assertSame(Coverage::Partial, $store->query(new RecordSlice($items, ['owner'], [7]))->getCoverage());
				self::assertNull($store->find($items->getKey(2)));

				$store->atomic($retry);
				self::assertSame(9, $store->getCurrent($row)->get('owner'));
				$store->remove($row, rememberDeletion: true);

				throw new RuntimeException('outer');
			});
		} catch (RuntimeException $error) {
			self::assertSame('outer', $error->getMessage());
		}

		self::assertSame($reference->record, $store->find($items->getKey(1)));
		self::assertSame(7, $reference->record->get($reference->getFieldName()));
		self::assertFalse($store->isDeleted($row));
		self::assertSame([$row], $store->query($items)->getAll());
		self::assertSame([$row], $store->query(new RecordSlice($items, ['owner'], [7]))->getAll());
		self::assertSame(Coverage::Full, $store->query(new RecordSlice($items, ['owner'], [7]))->getCoverage());
	}

	public function testLockRejectsOverlappingOperationsAndReleasesOnUnlock(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$collection = $definitions->build()->getCollection('items');

		$store = new RecordStore();
		$existing = $store->ingest($collection, ['id' => 1]);
		$existingKey = $collection->getKey(1);
		$unknownKey = $collection->getKey(2);

		self::assertFalse($store->isLocked());
		$store->lock();
		self::assertTrue($store->isLocked());

		try {
			try {
				$store->lock();
				self::fail('Expected double lock to throw LogicException.');
			} catch (LogicException $error) {
				self::assertStringContainsString('already locked', $error->getMessage());
			}

			try {
				$store->assertUnlocked();
				self::fail('Expected assertUnlocked() while locked to throw LogicException.');
			} catch (LogicException $error) {
				self::assertStringContainsString('locked', $error->getMessage());
			}

			try {
				$store->atomic(static fn () => self::fail('Unexpected atomic scope while locked.'));
				self::fail('Expected atomic() while locked to throw LogicException.');
			} catch (LogicException $error) {
				self::assertStringContainsString('locked', $error->getMessage());
			}

			self::assertSame($existing, $store->identify($existingKey));

			try {
				$store->identify($unknownKey);
				self::fail('Expected direct identify() for unknown key while locked to throw LogicException.');
			} catch (LogicException $error) {
				self::assertStringContainsString('locked', $error->getMessage());
			}
			self::assertNull($store->find($unknownKey));
		} finally {
			$store->unlock();
		}

		self::assertFalse($store->isLocked());
		$store->assertUnlocked();

		$registered = $store->identify($unknownKey);
		self::assertSame($registered, $store->find($unknownKey));

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('atomic operation');
		$store->atomic(fn () => $store->lock());
	}

	public function testChildSuccessFollowedByParentFailureRewindsBothScopes(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id')->unique('code');
		$items->field('id', 'int');
		$items->field('owner', 'int');
		$items->field('code', 'string');
		$items = $definitions->build()->getCollection('items');

		$store = new RecordStore();
		$existing = $store->ingest($items, ['id' => 1, 'owner' => 7, 'code' => 'a']);
		$store->markCoverage(new RecordSlice($items, ['owner'], [7]), Coverage::Partial);
		$childCreated = null;

		try {
			$store->atomic(static function () use ($store, $items, &$childCreated): void {
				// Child succeeds with both a brand-new record and an edit to an existing record.
				$store->atomic(static function () use ($store, $items, &$childCreated): void {
					$store->ingest($items, ['id' => 1, 'owner' => 8, 'code' => 'b']);
					$childCreated = $store->ingest($items, ['id' => 2, 'owner' => 8, 'code' => 'c']);
					$store->markCoverage(new RecordSlice($items, ['owner'], [8]), Coverage::Full);
				});

				self::assertSame(8, $store->find($items->getKey(1))?->get('owner'));
				self::assertSame($childCreated, $store->find($items->getKey(2)));
				self::assertSame(Coverage::Full, $store->query(new RecordSlice($items, ['owner'], [8]))->getCoverage());

				throw new RuntimeException('Parent failed after child committed');
			});
			self::fail('Parent scope must roll back.');
		} catch (RuntimeException $error) {
			self::assertSame('Parent failed after child committed', $error->getMessage());
		}

		self::assertNotNull($childCreated);
		self::assertSame([$existing], $store->query($items)->getAll());
		self::assertSame(7, $existing->get('owner'));
		self::assertSame('a', $existing->get('code'));
		self::assertSame($existing, $store->query(new RecordSlice($items, ['code'], ['a']))->getOne());
		self::assertNull($store->query(new RecordSlice($items, ['code'], ['b']))->getOne());
		self::assertNull($store->query(new RecordSlice($items, ['code'], ['c']))->getOne());
		self::assertNull($store->find($items->getKey(2)));
		self::assertSame('c', $childCreated->get('code'));
		self::assertTrue($childCreated->hasKey());
		self::assertSame(Coverage::Partial, $store->query(new RecordSlice($items, ['owner'], [7]))->getCoverage());
		self::assertSame(Coverage::Unknown, $store->query(new RecordSlice($items, ['owner'], [8]))->getCoverage());
	}

	public function testRepeatedSiblingScopesTakeIndependentSnapshots(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('owner', 'int');
		$items = $definitions->build()->getCollection('items');

		$store = new RecordStore();
		$row = $store->ingest($items, ['id' => 1, 'owner' => 10]);

		$store->atomic(static function () use ($store, $items, $row): void {
			// Sibling 1 succeeds: 10 -> 20
			$store->atomic(static function () use ($store, $items): void {
				$store->ingest($items, ['id' => 1, 'owner' => 20]);
				$store->markCoverage(new RecordSlice($items, ['owner'], [20]), Coverage::Full);
			});
			self::assertSame(20, $store->getCurrent($row)->get('owner'));

			// Sibling 2 aborts: 20 -> 30 must rewind to 20 (not 10)
			try {
				$store->atomic(static function () use ($store, $items): void {
					$store->ingest($items, ['id' => 1, 'owner' => 30]);
					$store->ingest($items, ['id' => 2, 'owner' => 30]);
					$store->markCoverage(new RecordSlice($items, ['owner'], [20]), Coverage::Partial);

					throw new RuntimeException('sibling-2');
				});
			} catch (RuntimeException $error) {
				self::assertSame('sibling-2', $error->getMessage());
			}
			self::assertSame(20, $store->getCurrent($row)->get('owner'));
			self::assertNull($store->find($items->getKey(2)));
			self::assertSame(Coverage::Full, $store->query(new RecordSlice($items, ['owner'], [20]))->getCoverage());

			// Sibling 3 succeeds: 20 -> 40
			$store->atomic(static function () use ($store, $items): void {
				$store->ingest($items, ['id' => 1, 'owner' => 40]);
				$store->ingest($items, ['id' => 3, 'owner' => 40]);
			});
			self::assertSame(40, $store->getCurrent($row)->get('owner'));

			// Sibling 4 aborts: 40 -> 50 must rewind to 40
			try {
				$store->atomic(static function () use ($store, $row): void {
					$store->remove($row, rememberDeletion: true);

					throw new RuntimeException('sibling-4');
				});
			} catch (RuntimeException $error) {
				self::assertSame('sibling-4', $error->getMessage());
			}
			self::assertFalse($store->isDeleted($row));
			self::assertSame(40, $store->getCurrent($row)->get('owner'));
			self::assertSame([$store->getCurrent($row)], $store->query(new RecordSlice($items, ['id'], [1]))->getAll());
		});

		self::assertSame(40, $store->getCurrent($row)->get('owner'));
		self::assertNotNull($store->find($items->getKey(3)));

		// Sibling scopes inside a later aborted outer scope must rewind all the way to 40.
		try {
			$store->atomic(static function () use ($store, $items): void {
				$store->atomic(static function () use ($store, $items): void {
					$store->ingest($items, ['id' => 1, 'owner' => 60]);
				});
				$store->atomic(static function () use ($store, $items): void {
					$store->ingest($items, ['id' => 1, 'owner' => 70]);
				});

				throw new RuntimeException('outer-abort');
			});
		} catch (RuntimeException $error) {
			self::assertSame('outer-abort', $error->getMessage());
		}

		self::assertSame(40, $store->getCurrent($row)->get('owner'));
	}

	public function testRollbackRemovesAppendedRecordsAcrossCollectionsEvenWhenRemovedMidScope(): void
	{
		$definitions = new Definitions();
		$alpha = $definitions->collection('alpha')->primaryKey('id')->field('id', 'int')->end();
		$beta = $definitions->collection('beta')->primaryKey('id')->field('id', 'int')->end();
		$registry = $definitions->build();
		$alpha = $registry->getCollection('alpha');
		$beta = $registry->getCollection('beta');
		$store = new RecordStore();
		$existingAlpha = $store->ingest($alpha, ['id' => 1]);
		$existingBeta = $store->ingest($beta, ['id' => 10]);

		try {
			$store->atomic(static function () use ($store, $alpha, $beta, $existingAlpha): void {
				// Remove the original row, then add and forget a temporary row in the same collection.
				$store->remove($existingAlpha, rememberDeletion: true);
				$ephemeral = $store->ingest($alpha, ['id' => 2]);
				$store->remove($ephemeral);
				unset($ephemeral);

				// Append in a nested scope on beta; its object id may match the freed record from alpha.
				$store->atomic(static function () use ($store, $beta): void {
					$store->ingest($beta, ['id' => 11]);
					$store->ingest($beta, ['id' => 12]);
				});

				throw new RuntimeException('rollback-across-collections');
			});
		} catch (RuntimeException $error) {
			self::assertSame('rollback-across-collections', $error->getMessage());
		}

		self::assertFalse($store->isDeleted($existingAlpha));
		self::assertSame([$existingAlpha], $store->query($alpha)->getAll());
		self::assertSame([$existingBeta], $store->query($beta)->getAll());
	}

	public function testIngestAllIsAtomicAcrossUniqueCollisionsMovesAndSlices(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id')->unique('code');
		$items->field('id', 'int');
		$items->field('owner', 'int');
		$items->field('code', 'string');
		$items = $definitions->build()->getCollection('items');

		$store = new RecordStore();
		$first = $store->ingest($items, ['id' => 1, 'owner' => 7, 'code' => 'a']);
		$second = $store->ingest($items, ['id' => 2, 'owner' => 7, 'code' => 'b']);
		$slice = new RecordSlice($items, ['owner'], [7]);
		$store->markCoverage($slice, Coverage::Full);

		// Intra-batch collision between two new rows leaves store and coverage untouched.
		try {
			$store->ingestAll([
				new Record($items, initialFields: ['id' => 1, 'owner' => 8, 'code' => 'x']),
				new Record($items, initialFields: ['id' => 3, 'owner' => 8, 'code' => 'dup']),
				new Record($items, initialFields: ['id' => 4, 'owner' => 8, 'code' => 'dup']),
			], [
				['slice' => new RecordSlice($items, ['owner'], [8]), 'coverage' => Coverage::Full, 'members' => []],
			]);
			self::fail('Expected intra-batch unique collision to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString("Identity collision on 'items'", $error->getMessage());
		}

		self::assertSame([$first, $second], $store->query($items)->getAll());
		self::assertSame($first, $store->findUnique($items, ['code' => 'a']));
		self::assertNull($store->find($items->getKey(3)));
		self::assertNull($store->find($items->getKey(4)));
		self::assertSame(Coverage::Full, $store->query($slice)->getCoverage());
		self::assertSame(Coverage::Unknown, $store->query(new RecordSlice($items, ['owner'], [8]))->getCoverage());

		// Intra-batch unique key move (row 1 vacates 'a' -> 'c', then row 3 claims 'a') preserves row 1's position.
		$moved1 = new Record($items, initialFields: ['id' => 1, 'owner' => 7, 'code' => 'c']);
		$claimed3 = new Record($items, initialFields: ['id' => 3, 'owner' => 7, 'code' => 'a']);
		$store->ingestAll(
			[$moved1, $claimed3],
			[['slice' => $slice, 'coverage' => Coverage::Full, 'members' => [$moved1, $second, $claimed3]]],
		);

		self::assertSame([1, 2, 3], array_map(static fn (Record $r): mixed => $r->get('id'), $store->query($items)->getAll()));
		self::assertSame([1, 2, 3], array_map(static fn (Record $r): mixed => $r->get('id'), $store->query($slice)->getAll()));
		self::assertSame(1, $store->findUnique($items, ['code' => 'c'])?->get('id'));
		self::assertSame(3, $store->findUnique($items, ['code' => 'a'])?->get('id'));
	}

	public function testIngestAllUnconfirmedPreservesConfirmationStateAndRejectsCompositeUniqueCollision(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('tenant', 'id')->unique('id');
		$items->field('tenant', 'int');
		$items->field('id', 'int');
		$items = $definitions->build()->getCollection('items');

		$store = new RecordStore();
		$confirmed = $store->ingest($items, ['tenant' => 1, 'id' => 10]);
		$identified = $store->identify($items->getKey(['tenant' => 1, 'id' => 20]));

		// Collision on unique subset of composite PK fails atomically before registering any row.
		try {
			$store->ingestAll([
				new Record($items, $items->getKey(['tenant' => 1, 'id' => 30])),
				new Record($items, $items->getKey(['tenant' => 2, 'id' => 10])),
			], confirm: false);
			self::fail('Expected composite unique subset collision to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString("Unique key violation in RecordStore on 'items'", $error->getMessage());
		}

		self::assertNull($store->find($items->getKey(['tenant' => 1, 'id' => 30])));
		self::assertTrue($store->isConfirmed($confirmed));
		self::assertFalse($store->isConfirmed($identified));

		// Valid unconfirmed batch marks only newly registered keys as unconfirmed.
		$store->ingestAll([
			new Record($items, $items->getKey(['tenant' => 1, 'id' => 10])),
			new Record($items, $items->getKey(['tenant' => 1, 'id' => 20])),
			new Record($items, $items->getKey(['tenant' => 1, 'id' => 30])),
		], confirm: false);

		self::assertTrue($store->isConfirmed($confirmed));
		self::assertFalse($store->isConfirmed($identified));
		$registered = $store->find($items->getKey(['tenant' => 1, 'id' => 30]));
		self::assertNotNull($registered);
		self::assertFalse($store->isConfirmed($registered));
	}
}
