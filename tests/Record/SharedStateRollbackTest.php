<?php

declare(strict_types=1);

namespace Tests\ON\Data\Record;

use DateTime;
use DateTimeImmutable;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\FieldTypeInterface;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;
use ON\Data\Record\ReadBatch;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Record\SharedState;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SharedStateRollbackTest extends TestCase
{
	public function testAtomicRollbackRestoresExactSharedStateReferenceThroughHeldReferences(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id')->unique('code');
		$items->field('id', 'int')->column('item_id');
		$items->field('legacyId', 'int')->column('item_id');
		$items->field('code', 'string');
		$items->field('price', 'int');
		$items = $definitions->build()->getCollection('items');

		$store = new RecordStore();
		$existing = $store->ingest($items, ['code' => 'a', 'price' => 100]);
		$refPrice = $existing->ref('price');
		$initialState = $existing->sharedState();

		self::assertFalse($existing->hasKey());
		self::assertFalse($existing->isDeleted());

		// No-op re-ingest preserves the exact SharedState instance without reallocating.
		$store->ingest($items, ['code' => 'a', 'price' => 100]);
		self::assertSame($initialState, $existing->sharedState());

		$newlyCreated = null;

		try {
			$store->atomic(static function () use ($store, $items, $existing, $initialState, &$newlyCreated): void {
				// Identify via primary-key alias, then mutate multiple times and delete.
				$store->ingest($items, ['code' => 'a', 'legacyId' => 1, 'price' => 200]);
				self::assertTrue($existing->hasKey());
				self::assertSame(1, $existing->get('id'));
				self::assertSame(1, $existing->get('legacyId'));
				self::assertNotSame($initialState, $existing->sharedState());

				$store->ingest($items, ['id' => 1, 'price' => 300]);
				$newlyCreated = $store->ingest($items, ['legacyId' => 2, 'code' => 'b', 'price' => 50]);
				self::assertTrue($newlyCreated->hasKey());
				self::assertSame(2, $newlyCreated->get('id'));

				$store->remove($existing);
				self::assertTrue($existing->isDeleted());

				throw new RuntimeException('abort');
			});
			self::fail('Atomic scope must abort.');
		} catch (RuntimeException $error) {
			self::assertSame('abort', $error->getMessage());
		}

		// Reinstalls the original immutable SharedState by reference on the same Record identity.
		self::assertSame($initialState, $existing->sharedState());
		self::assertFalse($existing->isDeleted());
		self::assertFalse($existing->hasKey());
		self::assertNull($existing->key());
		self::assertNull($existing->primaryKeyMap());
		self::assertFalse($existing->has('id'));
		self::assertFalse($existing->has('legacyId'));
		self::assertSame(100, $refPrice->record->get($refPrice->fieldName()));
		self::assertSame($existing, $store->findUnique($items, ['code'], ['a']));
		self::assertNull($store->find($items->getKey(1)));

		// Newly created record is restored to empty SharedState and removed from store.
		self::assertNotNull($newlyCreated);
		self::assertSame(SharedState::empty(), $newlyCreated->sharedState());
		self::assertFalse($newlyCreated->hasKey());
		self::assertSame([], $newlyCreated->fields());
		self::assertNull($store->find($items->getKey(2)));
		self::assertSame([$existing], $store->recordsOf($items));
	}

	public function testCompositeKeyCompletionAndRollbackThroughAliasRestoresPartialState(): void
	{
		$definitions = new Definitions();
		$links = $definitions->collection('links')
			->primaryKey('tenantId', 'itemId')
			->unique('token');
		$links->field('tenantId', 'int')->column('tenant_id');
		$links->field('itemId', 'int')->column('item_id');
		$links->field('itemAlias', 'int')->column('item_id');
		$links->field('token', 'string');
		$links = $definitions->build()->getCollection('links');

		$store = new RecordStore();
		$partial = $store->ingest($links, ['tenantId' => 5, 'token' => 't1']);
		$before = $partial->sharedState();
		self::assertFalse($partial->hasKey());

		try {
			$store->atomic(static function () use ($store, $links, $partial): void {
				$identified = $store->ingest($links, ['token' => 't1', 'itemAlias' => 42]);
				self::assertSame($partial, $identified);
				self::assertTrue($partial->hasKey());
				self::assertSame(['tenantId' => 5, 'itemId' => 42], $partial->primaryKeyMap());
				self::assertSame(42, $partial->get('itemId'));
				self::assertSame(42, $partial->get('itemAlias'));

				throw new RuntimeException('abort composite');
			});
			self::fail('Expected rollback.');
		} catch (RuntimeException $error) {
			self::assertSame('abort composite', $error->getMessage());
		}

		self::assertSame($before, $partial->sharedState());
		self::assertFalse($partial->hasKey());
		self::assertFalse($partial->has('itemId'));
		self::assertFalse($partial->has('itemAlias'));
		self::assertSame(5, $partial->get('tenantId'));
		self::assertNull($store->find($links->getKey([5, 42])));
	}

	public function testUnchangedObservationStillCountsForConflictDetection(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('label', 'string')->column('title');
		$items->field('alias', 'string')->column('title');
		$items = $definitions->build()->getCollection('items');

		$store = new RecordStore();
		$record = $store->ingest($items, ['id' => 1, 'label' => 'A']);
		$stateBefore = $record->sharedState();

		$batch = new ReadBatch($store);
		// First observation matches the already-managed value ('A'), causing no mutation.
		$batch->add($items, ['id' => 1, 'label' => 'A']);

		try {
			// Second observation supplies a conflicting value via a shared alias.
			$batch->add($items, ['id' => 1, 'alias' => 'B']);
			self::fail('Conflicting second observation must fail even when the first matched managed state.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('disagree on field', $error->getMessage());
		}

		self::assertSame($stateBefore, $record->sharedState());
		self::assertSame('A', $record->get('label'));
		self::assertSame('A', $record->get('alias'));
	}

	public function testBuiltInFieldTypesPreserveCanonicalValueSemanticsAcrossRollback(): void
	{
		$definitions = new Definitions();
		$events = $definitions->collection('events')->primaryKey('id');
		$events->field('id', 'int');
		$events->field('day', 'date');
		$events->field('at', 'datetime');
		$events->field('meta', 'json');
		$events = $definitions->build()->getCollection('events');

		$gateway = ConversionGateway::createDefault();
		$mutableDay = new DateTime('2026-01-10 14:30:00');
		$mutableAt = new DateTime('2026-01-10 14:30:45');
		$dayField = LeafNodeResolution::named('day', 'date');
		$atField = LeafNodeResolution::named('at', 'datetime');
		$metaField = LeafNodeResolution::named('meta', 'json');

		$canonicalDay = $gateway->to(StorageRepresentation::class, $mutableDay, PhpRepresentation::class, $dayField);
		$canonicalAt = $gateway->to(StorageRepresentation::class, $mutableAt, PhpRepresentation::class, $atField);
		$canonicalMeta = $gateway->to(StorageRepresentation::class, '{"tags":["alpha"]}', PhpRepresentation::class, $metaField);

		self::assertInstanceOf(DateTimeImmutable::class, $canonicalDay);
		self::assertInstanceOf(DateTimeImmutable::class, $canonicalAt);

		$store = new RecordStore();
		$record = $store->ingest($events, [
			'id' => 1,
			'day' => $canonicalDay,
			'at' => $canonicalAt,
			'meta' => $canonicalMeta,
		]);

		// Mutating caller-owned inputs or local array copies cannot affect confirmed SharedState.
		$mutableDay->modify('+5 days');
		$mutableAt->modify('+2 hours');
		$localMeta = $record->get('meta');
		$localMeta['tags'][] = 'mutated-locally';

		try {
			$store->atomic(static function () use ($store, $events, $gateway, $dayField, $atField, $metaField): void {
				$store->ingest($events, [
					'id' => 1,
					'day' => $gateway->to(StorageRepresentation::class, '2026-05-01', PhpRepresentation::class, $dayField),
					'at' => $gateway->to(StorageRepresentation::class, '2026-05-01 09:00:00', PhpRepresentation::class, $atField),
					'meta' => $gateway->to(StorageRepresentation::class, '{"tags":["beta"]}', PhpRepresentation::class, $metaField),
				]);

				throw new RuntimeException('rollback values');
			});
		} catch (RuntimeException $error) {
			self::assertSame('rollback values', $error->getMessage());
		}

		self::assertSame('2026-01-10', $record->get('day')->format('Y-m-d'));
		self::assertSame('2026-01-10 14:30:45', $record->get('at')->format('Y-m-d H:i:s'));
		self::assertSame(['tags' => ['alpha']], $record->get('meta'));
	}

	public function testCustomImmutableValueFieldTypeProtectsHistoricalSnapshotsOnRollback(): void
	{
		$definitions = new Definitions();
		$products = $definitions->collection('products')->primaryKey('id');
		$products->field('id', 'int');
		$products->field('price', 'immutable_money');
		$products = $definitions->build()->getCollection('products');

		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->register(ImmutableMoneyFieldType::class);
		$priceField = LeafNodeResolution::named('price', 'immutable_money');

		$input = new MutableMoneyInput(1200, 'USD');
		$canonical = $gateway->to(StorageRepresentation::class, $input, PhpRepresentation::class, $priceField);
		self::assertInstanceOf(ImmutableMoney::class, $canonical);

		$store = new RecordStore();
		$record = $store->ingest($products, ['id' => 1, 'price' => $canonical]);

		// Mutating the original input object after conversion does not corrupt confirmed state.
		$input->cents = 9999;
		$input->currency = 'EUR';

		try {
			$store->atomic(static function () use ($store, $products, $gateway, $priceField): void {
				$next = $gateway->to(StorageRepresentation::class, new MutableMoneyInput(2500, 'BRL'), PhpRepresentation::class, $priceField);
				$store->ingest($products, ['id' => 1, 'price' => $next]);

				throw new RuntimeException('rollback custom value');
			});
		} catch (RuntimeException $error) {
			self::assertSame('rollback custom value', $error->getMessage());
		}

		$restored = $record->get('price');
		self::assertInstanceOf(ImmutableMoney::class, $restored);
		self::assertSame(1200, $restored->cents);
		self::assertSame('USD', $restored->currency);
	}
}

final class MutableMoneyInput
{
	public function __construct(
		public int $cents,
		public string $currency,
	) {
	}
}

final readonly class ImmutableMoney
{
	public function __construct(
		public int $cents,
		public string $currency,
	) {
	}
}

final class ImmutableMoneyFieldType implements FieldTypeInterface
{
	public static function getNames(): array
	{
		return ['immutable_money'];
	}

	public static function toPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		if ($value instanceof ImmutableMoney) {
			return $value;
		}
		if ($value instanceof MutableMoneyInput) {
			return new ImmutableMoney($value->cents, $value->currency);
		}

		[$cents, $currency] = explode(':', (string) $value, 2);

		return new ImmutableMoney((int) $cents, $currency);
	}

	public static function fromPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		assert($value instanceof ImmutableMoney);

		return $value->cents . ':' . $value->currency;
	}
}
