<?php

declare(strict_types=1);

namespace Tests\ON\Data\Record;

use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Query\Result\ResultContext;
use ON\Data\Record\Record;
use ON\Data\Record\RecordContextInterface;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage as Coverage;
use OutOfBoundsException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use WeakReference;

final class AtomicRecordStoreTest extends TestCase
{
	public function testContextSavepointsKeepFirstChangeAndNeverRetainTheOwner(): void
	{
		$definitions = new Definitions();
		$definitions->collection('items')->primaryKey('id')->field('id', 'int');
		$store = new RecordStore();
		$record = $store->ingest($definitions->build()->getCollection('items'), ['id' => 1]);
		$owner = new stdClass();
		$other = new stdClass();
		$makeContext = static fn (mixed $price): RecordContextInterface => new readonly class ($price) implements RecordContextInterface {
			public function __construct(private mixed $price)
			{
			}

			public function has(string $path): bool
			{
				return $path === 'price';
			}

			public function get(string $path): mixed
			{
				if ($path !== 'price') {
					throw new OutOfBoundsException("Path '{$path}' is not loaded in this context.");
				}

				return $this->price;
			}
		};
		$store->bind($record, $owner, $makeContext(10));

		try {
			$store->atomic(function () use ($record, $owner, $other, $store, $makeContext): void {
				$store->bind($record, $owner, $makeContext(20));

				try {
					$store->atomic(function () use ($record, $owner, $store, $makeContext): void {
						$store->bind($record, $owner, $makeContext(30));
						$store->bind($record, $owner, null);

						throw new RuntimeException('inner');
					});
				} catch (RuntimeException $error) {
					self::assertSame('inner', $error->getMessage());
				}
				self::assertTrue($record->has('price', $owner));
				self::assertSame(20, $record->get('price', $owner));
				$store->atomic(function () use ($record, $owner, $other, $store, $makeContext): void {
					$store->bind($record, $owner, $makeContext(40));
					$store->bind($record, $other, $makeContext(null));
				});
				self::assertSame(40, $record->get('price', $owner));
				self::assertTrue($record->has('price', $other));
				self::assertNull($record->get('price', $other));
				$temporary = new stdClass();
				$weak = WeakReference::create($temporary);
				$store->bind($record, $temporary, $makeContext(0));
				unset($temporary);
				self::assertNull($weak->get());

				throw new RuntimeException('outer');
			});
		} catch (RuntimeException $error) {
			self::assertSame('outer', $error->getMessage());
		}
		self::assertSame(10, $record->get('price', $owner));
		self::assertFalse($record->has('price', $other));
		self::assertNull($record->context($other));
		$weak = WeakReference::create($owner);
		unset($owner, $error);
		self::assertNull($weak->get());
	}

	public function testContextualGetAndHasNeverFallBackToUnselectedCanonicalFields(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('name', 'string')->nullable(true);
		$items->field('secret', 'string');
		$collection = $definitions->build()->getCollection('items');

		$store = new RecordStore();
		$record = $store->ingest($collection, ['id' => 1, 'name' => null, 'secret' => 'hidden']);
		$context = new stdClass();
		$store->bind($record, $context, new ResultContext(
			fields: [
				'title' => ['', 'name'],
				'optionalFlat' => ['missing', 'label'],
			],
			sources: ['' => $record],
			values: ['computedNull' => null],
			relations: [
				'cover' => ['members' => [], 'singular' => true],
				'tags' => ['members' => [], 'singular' => false],
			],
		));

		// Context-free path reads canonical shared fields only.
		self::assertTrue($record->has('secret'));
		self::assertSame('hidden', $record->get('secret'));
		self::assertFalse($record->has('title'));
		self::assertFalse($record->has('computedNull'));
		self::assertFalse($record->has('cover'));

		// Contextual path resolves selected aliases, optional nulls, computed values and relations.
		self::assertTrue($record->has('title', $context));
		self::assertNull($record->get('title', $context));
		self::assertTrue($record->has('optionalFlat', $context));
		self::assertNull($record->get('optionalFlat', $context));
		self::assertTrue($record->has('computedNull', $context));
		self::assertNull($record->get('computedNull', $context));
		self::assertTrue($record->has('cover', $context));
		self::assertNull($record->get('cover', $context));
		self::assertTrue($record->has('tags', $context));
		self::assertSame([], $record->get('tags', $context));

		// Unselected canonical fields and unknown contexts stay unavailable.
		self::assertFalse($record->has('secret', $context));
		self::assertFalse($record->has('id', $context));
		self::assertFalse($record->has('title', new stdClass()));
		foreach ([['secret', $context], ['id', $context], ['title', new stdClass()]] as [$path, $ctx]) {
			try {
				$record->get($path, $ctx);
				self::fail("Expected '{$path}' to throw OutOfBoundsException.");
			} catch (OutOfBoundsException) {
				$this->addToAssertionCount(1);
			}
		}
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
		self::assertSame($record, $store->ingest($items, ['code' => 'a', 'label' => 'new']));
		self::assertSame($original, $record);
		self::assertSame('new', $original->get('label'));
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
		self::assertSame($record, $store->ingest($items, ['id' => 1, 'code' => 'a']));
		self::assertSame($record, $store->ingest($items, ['tenant' => 7, 'code' => 'a', 'label' => 'merged']));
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
		$store->reconcileRead($links, [], [
			['slice' => new RecordSlice($links, ['postId'], [1]), 'coverage' => Coverage::Full],
		]);

		self::assertSame([], $store->query(new RecordSlice($links, ['postId'], [1]))->getAll());
		self::assertSame(Coverage::Full, $store->query(new RecordSlice($links, ['postId'], [1]))->getCoverage());
		self::assertSame([$other], $store->query($links)->getAll());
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
		$store->markCoverage(new RecordSlice($items, ['owner'], [7]), Coverage::Full);
		$indexes = $store->getIndexedFields($items);
		$error = new RuntimeException('Later branch failed');

		try {
			$store->atomic(function () use ($store, $items, $first, $second, $external, $error): void {
				$store->ingest($items, ['id' => 1, 'owner' => 8], $first);
				$store->atomic(function () use ($store, $items, $first, $second, $external): void {
					$store->remove($first);
					$store->evict($second);
					$store->ingest($items, ['code' => 'a', 'id' => 3], $external);
					$store->invalidateCollection($items);
					$store->query(new RecordSlice($items, ['owner', 'id'], [8, 1]))->getAll();
				});

				throw $error;
			});
		} catch (RuntimeException $caught) {
			self::assertSame($error, $caught);
		}

		self::assertFalse($first->isDeleted());
		self::assertFalse($first->hasKey());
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
		$store->markCoverage(new RecordSlice($items, ['owner'], [7]), Coverage::Full);
		$empty = static fn () => $store->reconcileRead($items, [], [
			['slice' => new RecordSlice($items, ['owner'], [7]), 'coverage' => Coverage::Full],
		]);

		try {
			$store->atomic(function () use ($row, $store, $items, $empty): void {
				$store->identify($items->getKey(2));

				try {
					$store->atomic(function () use ($row, $store, $items): void {
						$store->evict($row);
						self::assertSame(Coverage::Unknown, $store->query(new RecordSlice($items, ['owner'], [7]))->getCoverage());

						throw new RuntimeException('inner');
					});
				} catch (RuntimeException $error) {
					self::assertSame('inner', $error->getMessage());
				}
				self::assertSame(Coverage::Full, $store->query(new RecordSlice($items, ['owner'], [7]))->getCoverage());
				$empty();
				self::assertFalse($row->has('owner'));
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
		$store->markCoverage(new RecordSlice($items, ['owner'], [7]), Coverage::Full);

		try {
			$store->atomic(function () use ($store, $items, $row): void {
				$store->ingest($items, ['id' => 1, 'owner' => 8]);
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
				self::assertSame(9, $row->get('owner'));
				$store->remove($row);

				throw new RuntimeException('outer');
			});
		} catch (RuntimeException $error) {
			self::assertSame('outer', $error->getMessage());
		}

		self::assertSame($reference->record, $store->find($items->getKey(1)));
		self::assertSame(7, $reference->record->get($reference->getFieldName()));
		self::assertFalse($row->isDeleted());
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
		self::assertSame([], $childCreated->getFields());
		self::assertFalse($childCreated->hasKey());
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
			self::assertSame(20, $row->get('owner'));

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
			self::assertSame(20, $row->get('owner'));
			self::assertNull($store->find($items->getKey(2)));
			self::assertSame(Coverage::Full, $store->query(new RecordSlice($items, ['owner'], [20]))->getCoverage());

			// Sibling 3 succeeds: 20 -> 40
			$store->atomic(static function () use ($store, $items): void {
				$store->ingest($items, ['id' => 1, 'owner' => 40]);
				$store->ingest($items, ['id' => 3, 'owner' => 40]);
			});
			self::assertSame(40, $row->get('owner'));

			// Sibling 4 aborts: 40 -> 50 must rewind to 40
			try {
				$store->atomic(static function () use ($store, $row): void {
					$store->remove($row);

					throw new RuntimeException('sibling-4');
				});
			} catch (RuntimeException $error) {
				self::assertSame('sibling-4', $error->getMessage());
			}
			self::assertFalse($row->isDeleted());
			self::assertSame(40, $row->get('owner'));
			self::assertSame([$row], $store->query(new RecordSlice($items, ['id'], [1]))->getAll());
		});

		self::assertSame(40, $row->get('owner'));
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

		self::assertSame(40, $row->get('owner'));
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
				// Establish order undo for alpha, then append and evict an ephemeral record in alpha.
				$store->remove($existingAlpha);
				$ephemeral = $store->ingest($alpha, ['id' => 2]);
				$store->evict($ephemeral);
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

		self::assertFalse($existingAlpha->isDeleted());
		self::assertSame([$existingAlpha], $store->query($alpha)->getAll());
		self::assertSame([$existingBeta], $store->query($beta)->getAll());
	}
}
