<?php

declare(strict_types=1);

namespace Tests\ON\Data\Record;

use DateTime;
use LogicException;
use ON\Data\Database\DatabaseRepresentation;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\FieldTypeInterface;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;
use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RecordStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RecordVersionRollbackTest extends TestCase
{
	public function testRollbackRestoresMembershipWithoutRewritingHeldVersions(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id')->unique('code');
		$items->field('id', 'int')->column('item_id');
		$items->field('code', 'string');
		$items->field('price', 'int');
		$items = $definitions->build()->getCollection('items');

		$store = new RecordStore();
		$existing = $store->ingest($items, ['id' => 1, 'code' => 'a', 'price' => 100]);
		$refPrice = $existing->ref('price');
		$newlyCreated = null;

		try {
			$store->atomic(static function () use ($store, $items, $existing, &$newlyCreated): void {
				$updated = $store->ingest($items, ['code' => 'a', 'id' => 1, 'price' => 200]);
				self::assertSame($updated->getIdentity(), $existing->getIdentity());
				self::assertSame(100, $existing->get('price'));
				self::assertSame(200, $updated->get('price'));

				$store->ingest($items, ['id' => 1, 'price' => 300]);
				$newlyCreated = $store->ingest($items, ['id' => 2, 'code' => 'b', 'price' => 50]);
				self::assertTrue($newlyCreated->hasKey());
				self::assertSame(2, $newlyCreated->get('id'));

				$store->remove($existing, rememberDeletion: true);
				self::assertTrue($store->isDeleted($existing));

				throw new RuntimeException('abort');
			});
			self::fail('Atomic scope must abort.');
		} catch (RuntimeException $error) {
			self::assertSame('abort', $error->getMessage());
		}

		self::assertFalse($store->isDeleted($existing));
		self::assertSame(100, $refPrice->record->get($refPrice->getFieldName()));
		self::assertSame($existing, $store->query(new RecordSlice($items, ['code'], ['a']))->getOne());
		self::assertSame($existing, $store->find($items->getKey(1)));

		self::assertNotNull($newlyCreated);
		self::assertSame(50, $newlyCreated->get('price'));
		self::assertNull($store->find($items->getKey(2)));
		self::assertSame([$existing], $store->query($items)->getAll());
	}

	public function testCompositeKeyCompletionAndRollbackRestoresPartialState(): void
	{
		$definitions = new Definitions();
		$links = $definitions->collection('links')
			->primaryKey('tenantId', 'itemId')
			->unique('token');
		$links->field('tenantId', 'int')->column('tenant_id');
		$links->field('itemId', 'int')->column('item_id');
		$links->field('token', 'string');
		$links = $definitions->build()->getCollection('links');

		$store = new RecordStore();
		$partial = $store->ingest($links, ['tenantId' => 5, 'token' => 't1']);
		self::assertTrue($store->query($links)->isEmpty());
		self::assertFalse($partial->hasKey());

		try {
			$store->atomic(static function () use ($store, $links, $partial): void {
				$identified = $store->ingest($links, ['token' => 't1', 'itemId' => 42], $partial);
				self::assertSame($identified, $store->findUnique($links, ['token' => 't1']));
				self::assertTrue($identified->hasKey());
				self::assertSame(['tenantId' => 5, 'itemId' => 42], $identified->getKey()?->getValues());
				self::assertSame(42, $identified->get('itemId'));

				throw new RuntimeException('abort composite');
			});
			self::fail('Expected rollback.');
		} catch (RuntimeException $error) {
			self::assertSame('abort composite', $error->getMessage());
		}

		self::assertNull($store->findUnique($links, ['token' => 't1']));
		self::assertFalse($partial->hasKey());
		self::assertFalse($partial->has('itemId'));
		self::assertSame(5, $partial->get('tenantId'));
		self::assertNull($store->find($links->getKey([5, 42])));
	}

	public function testCompletingPartialCompositeKeyUsesManagedFieldsAndIndexes(): void
	{
		$definitions = new Definitions();
		$links = $definitions->collection('links')->primaryKey('tenant', 'item')->unique('token');
		$links->field('tenant', 'int');
		$links->field('item', 'int');
		$links->field('token', 'string');
		$links->field('owner', 'int');
		$links->field('note', 'string');
		$links = $definitions->build()->getCollection('links');
		$store = new RecordStore();
		$partial = $store->ingest($links, ['tenant' => 5, 'token' => 'old', 'owner' => 7]);
		$managed = $store->ingest($links, ['tenant' => 5, 'item' => 42, 'token' => 'new', 'owner' => 8, 'note' => 'kept']);
		$slice = $store->query($links)->where('owner', 8);
		self::assertSame([$managed], $slice->getAll());

		$completed = $store->ingest($links, ['item' => 42], $partial);
		self::assertSame($managed, $completed);
		self::assertSame($managed, $store->find($links->getKey([5, 42])));
		self::assertSame($managed, $store->findUnique($links, ['token' => 'new']));
		self::assertNull($store->findUnique($links, ['token' => 'old']));
		self::assertSame([$managed], $slice->getAll());
		self::assertTrue($store->query($links)->where('owner', 7)->isEmpty());
		self::assertSame('kept', $completed->get('note'));
		self::assertFalse($partial->hasKey());
		self::assertSame('old', $partial->get('token'));

		$updated = $store->ingest($links, ['item' => 42, 'note' => null], $partial);
		self::assertNull($updated->get('note'));
		self::assertSame('new', $updated->get('token'));
		self::assertSame([$updated], $slice->getAll());
	}

	public function testStaleTargetMergesIntoLatestVersionAndCannotReviveADeletedRow(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id')->unique('code');
		$items->field('id', 'int');
		$items->field('code', 'string');
		$items->field('owner', 'int');
		$items = $definitions->build()->getCollection('items');
		$store = new RecordStore();
		$first = $store->ingest($items, ['id' => 1, 'code' => 'a', 'owner' => 3]);
		$store->ingest($items, ['id' => 1, 'code' => 'b']);
		$latest = $store->ingest($items, ['owner' => null], $first);
		self::assertSame('a', $first->get('code'));
		self::assertSame('b', $latest->get('code'));
		self::assertNull($latest->get('owner'));
		self::assertNull($store->findUnique($items, ['code' => 'a']));
		self::assertSame($latest, $store->findUnique($items, ['code' => 'b']));
		self::assertTrue($first->ref('id')->equals($latest->ref('id')));
		self::assertFalse($first->ref('id')->equals($latest->ref('owner')));

		$store->remove($first, rememberDeletion: true);
		$replacement = $store->ingest($items, ['id' => 1, 'code' => 'c']);
		self::assertTrue($store->isDeleted($latest));
		self::assertTrue($store->isDeleted($first));
		self::assertFalse($store->isDeleted($replacement));
		self::assertSame($first, $store->getCurrent($first));
		self::assertSame('a', $first->get('code'));
		$reference = $first->ref('code');
		self::assertSame($reference, $reference->resolve(store: $store));
		self::assertSame('c', $replacement->ref('code')->resolve(store: $store));
		$store->remove($first);
		self::assertTrue($store->isDeleted($first));
		self::assertSame($replacement, $store->find($first->getKey()));
		$this->expectException(LogicException::class);
		$store->ingest($items, ['owner' => 1], $first);
	}

	public function testIdentityIsIndependentOfVersionAndKeyInstance(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('price', 'int');
		$items = $definitions->build()->getCollection('items');
		$first = new Record($items, $items->getKey(1), ['price' => 10]);
		$second = new Record($items, $items->getKey(1), ['price' => 15]);

		self::assertNotSame($first->getKey(), $second->getKey());
		self::assertSame($first->getIdentity(), $second->getIdentity());
		self::assertNotSame($first->getFields(), $second->getFields());
		self::assertNotSame($first->getIdentity(), (new Record($items, $items->getKey('1')))->getIdentity());
	}

	public function testKeylessRowsRemainSeparateEvenWithAnAlternateUniqueTuple(): void
	{
		$definitions = new Definitions();
		$links = $definitions->collection('links')->unique(['owner', 'target']);
		$links->field('owner', 'int');
		$links->field('target', 'int');
		$links = $definitions->build()->getCollection('links');
		$store = new RecordStore();
		$row = ['owner' => 1, 'target' => 2];
		$first = $store->ingest($links, $row);
		$second = $store->ingest($links, $row);
		self::assertNull($first->getKey());
		self::assertNotSame($first->getIdentity(), $second->getIdentity());
		self::assertFalse($first->ref('target')->equals($second->ref('target')));
		self::assertNull($store->findUnique($links, $row));
		self::assertTrue($store->query($links)->isEmpty());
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
		$dayField = $events->getField('day');
		$atField = $events->getField('at');
		$metaField = $events->getField('meta');

		$canonicalDay = $gateway->to(PhpRepresentation::class, $mutableDay, StorageRepresentation::class, LeafNodeResolution::fromField($dayField));
		$canonicalAt = $gateway->to(PhpRepresentation::class, $mutableAt, StorageRepresentation::class, LeafNodeResolution::fromField($atField));
		$canonicalMeta = $gateway->to(DatabaseRepresentation::class, '{"tags":["alpha"]}', StorageRepresentation::class, LeafNodeResolution::fromField($metaField));

		self::assertSame('2026-01-10', $canonicalDay);
		self::assertSame('2026-01-10 14:30:45', $canonicalAt);

		$store = new RecordStore();
		$record = $store->ingest($events, [
			'id' => 1,
			'day' => $canonicalDay,
			'at' => $canonicalAt,
			'meta' => $canonicalMeta,
		]);

		// Mutating caller-owned inputs or local array copies cannot affect confirmed record versions.
		$mutableDay->modify('+5 days');
		$mutableAt->modify('+2 hours');
		$localMeta = $gateway->to(StorageRepresentation::class, $record->get('meta'), PhpRepresentation::class, LeafNodeResolution::fromField($metaField));
		$localMeta['tags'][] = 'mutated-locally';

		try {
			$store->atomic(static function () use ($store, $events, $gateway, $dayField, $atField, $metaField): void {
				$store->ingest($events, [
					'id' => 1,
					'day' => $gateway->to(DatabaseRepresentation::class, '2026-05-01', StorageRepresentation::class, LeafNodeResolution::fromField($dayField)),
					'at' => $gateway->to(DatabaseRepresentation::class, '2026-05-01 09:00:00', StorageRepresentation::class, LeafNodeResolution::fromField($atField)),
					'meta' => $gateway->to(DatabaseRepresentation::class, '{"tags":["beta"]}', StorageRepresentation::class, LeafNodeResolution::fromField($metaField)),
				]);

				throw new RuntimeException('rollback values');
			});
		} catch (RuntimeException $error) {
			self::assertSame('rollback values', $error->getMessage());
		}

		self::assertSame('2026-01-10', $record->get('day'));
		self::assertSame('2026-01-10 14:30:45', $record->get('at'));
		self::assertSame('{"tags":["alpha"]}', $record->get('meta'));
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
		$priceField = $products->getField('price');

		$input = new MutableMoneyInput(1200, 'USD');
		$canonical = $gateway->to(PhpRepresentation::class, $input, StorageRepresentation::class, LeafNodeResolution::fromField($priceField));
		self::assertSame('1200:USD', $canonical);

		$store = new RecordStore();
		$record = $store->ingest($products, ['id' => 1, 'price' => $canonical]);

		// Mutating the original input object after conversion does not corrupt confirmed state.
		$input->cents = 9999;
		$input->currency = 'EUR';

		try {
			$store->atomic(static function () use ($store, $products, $gateway, $priceField): void {
				$next = $gateway->to(PhpRepresentation::class, new MutableMoneyInput(2500, 'BRL'), StorageRepresentation::class, LeafNodeResolution::fromField($priceField));
				$store->ingest($products, ['id' => 1, 'price' => $next]);

				throw new RuntimeException('rollback custom value');
			});
		} catch (RuntimeException $error) {
			self::assertSame('rollback custom value', $error->getMessage());
		}

		$restored = $gateway->to(StorageRepresentation::class, $record->get('price'), PhpRepresentation::class, LeafNodeResolution::fromField($priceField));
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
		assert($value instanceof ImmutableMoney || $value instanceof MutableMoneyInput);

		return $value->cents . ':' . $value->currency;
	}
}
