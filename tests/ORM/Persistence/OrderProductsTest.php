<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\Attribute\MapCollection;
use ON\Data\Mapper\Attribute\MapFrom;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Schema\ObjectSelection;
use ON\Data\Schema\RepresentationSchema;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use stdClass;

#[RequiresPhpExtension('pdo_sqlite')]
final class OrderProductsTest extends TestCase
{
	public function testRelationAliasCannotHideAnExposedField(): void
	{
		[$orders] = $this->fixture();
		$this->expectException(RelationSelectionException::class);
		$orders->products->relation('manufacturer', as: 'quantity');
	}

	public function testNameOnlyCountsItemsAndPagesPerOrder(): void
	{
		[$orders] = $this->fixture();
		$orders->products->select('name');
		$item = $orders->projection()->getRelation('products')->getRelatedSchema();
		self::assertSame(['name' => $item->getField('name')], $item->getNodes());
		self::assertSame(['orderId', 'productId', 'slot'], $item->getSource([])->getPrimaryKeyPaths());
		self::assertTrue($item->getBindings()['slot']->isImplicit());
		$product = ['name' => 'Keyboard'];
		self::assertSame([[$product, $product], [$product]], array_column($orders->fetchAll(), 'products'));
		$orders->products->offset(1)->limit(1);
		self::assertSame([[$product], []], array_column($orders->fetchAll(), 'products'));
	}

	public function testNameOnlyDetachFromPageSurvivesRollbackAndPreservesSharedEdits(): void
	{
		[$orders, $session, $db] = $this->fixture();
		$orders->products->select('name');
		$orders->to(stdClass::class)->writable($session);
		$full = $orders->fetchOne(1);
		$orders->products->offset(1)->limit(1);
		$page = $orders->fetchOne(1);
		self::assertCount(1, $page->products);
		$first = $session->representations->trackedOf($full->products[0]);
		$second = $session->representations->trackedOf($page->products[0]);
		self::assertSame($first->rootRecord(), $second->rootRecord());
		self::assertSame('products', $first->rootRecord()->collection->getName());
		self::assertSame(1, $first->occurrence->get('slot'));
		self::assertSame(2, $second->occurrence->get('slot'));
		$full->products[0]->name = 'Edited';
		$session->relation($page, 'products')->detach($page->products[0]);
		self::assertFalse($session->flush(forceRollback: true));
		self::assertCount(2, $full->products);
		self::assertSame('Edited', $full->products[0]->name);
		self::assertCount(2, $db->fetchAll('SELECT * FROM order_items WHERE order_id=1'));
		self::assertTrue($session->flush());
		self::assertSame([], $page->products);
		self::assertSame(['Edited'], array_column($full->products, 'name'));
		self::assertSame([['slot' => 1]], $db->fetchAll('SELECT slot FROM order_items WHERE order_id=1'));
		self::assertSame(['name' => 'Edited'], $db->fetchOne('SELECT name FROM products'));
		self::assertTrue($session->flush());
	}

	#[TestWith(['product'])]
	#[TestWith(['sku'])]
	#[TestWith([null])]
	public function testSelectionFollowsActualLinksAndReopens(?string $link): void
	{
		[$orders, $session, $db] = $this->fixture($link);
		$products = $orders->products;
		$products->select('name', $products->quantity->as('line.qty'), $products->manufacturer->name->as('manufacturerName'));
		$products->manufacturer->select('name');
		$schema = $orders->projection();
		$item = $schema->getRelation('products')->getRelatedSchema();
		$step = $link ?? 'products';
		self::assertSame([$step], $item->getField('name')->getSourcePath());
		self::assertSame([], $item->getField('line.qty')->getSourcePath());
		self::assertFalse($item->getField('line.qty')->isWritable());
		self::assertSame([$step, 'manufacturer'], $item->getField('manufacturerName')->getSourcePath());
		self::assertSame([$step, 'manufacturer'], $item->getRelation('manufacturer')->getSourcePath());
		$expected = array_map(static fn ($n) => ['name' => 'Keyboard', 'line.qty' => $n, 'manufacturerName' => 'Acme', 'manufacturer' => ['name' => 'Acme']], [2, 5]);
		$query = DataRuntime::fromDatabase($db)->query($schema);
		self::assertSame($expected, $query->fetchOne(1)['products']);
		$order = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$order->products[0]->{'line.qty'} = 99;
		$order->products[0]->manufacturerName = 'New';
		self::assertTrue($session->flush());
		self::assertSame('New', $order->products[1]->manufacturer->name);
		self::assertSame(['qty' => 2], $db->fetchOne('SELECT qty FROM order_items WHERE order_id=1 AND slot=1'));
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testDtoNamedAndFluentSelectionsBindTheSameItemFields(bool $writable): void
	{
		[$orders] = $this->fixture('sku', writable: $writable);
		$named = new RepresentationSchema($orders->getCollection(), [
			'id', 'products' => ['name', 'quantity', 'maker' => 'manufacturer.name'],
		]);
		$fluent = $orders->copy()->select('id');
		$fluent->products->select('name', 'quantity', $fluent->products->manufacturer->name->as('maker'));
		$dto = $orders->to(OrderDto::class)->projection();
		$expected = $named->getRelation('products')->getRelatedSchema();
		self::assertSame($writable, $expected->getField('quantity')->isWritable());
		foreach ([$dto, $fluent->projection()] as $schema) {
			$actual = $schema->getRelation('products')->getRelatedSchema();
			self::assertSame($expected->getOrigin(), $actual->getOrigin());
			self::assertEquals($expected->getBindings(), $actual->getBindings());
		}
		self::assertSame([2, 5], array_column($orders->fetchOne(1)->products, 'quantity'));
		self::assertSame($dto, $orders->getFetchSchema());
	}

	public function testDtoAndReusableGroupsShareTheSameSources(): void
	{
		[$orders, $session, $db] = $this->fixture(writable: true);
		$schema = new RepresentationSchema($orders->getCollection(), [
			'id', 'products' => [new ObjectSelection('line', units: 'quantity', maker: 'manufacturer.name')],
		]);
		$query = DataRuntime::fromDatabase($db)->query($schema);
		self::assertSame([['line' => ['units' => 2, 'maker' => 'Acme']], ['line' => ['units' => 5, 'maker' => 'Acme']]], $query->fetchOne(1)['products']);
		$order = $orders->to(OrderDto::class)->writable($session)->fetchOne(1);
		self::assertSame([2, 5], array_column($order->products, 'quantity'));
		self::assertSame('Acme', $order->products[0]->maker);
		$order->products[1]->quantity = 7;
		$order->products[0]->name = 'New';
		self::assertTrue($session->flush());
		self::assertSame('New', $order->products[1]->name);
		self::assertSame([2, 7], array_column($db->fetchAll('SELECT qty FROM order_items WHERE order_id=1 ORDER BY slot'), 'qty'));
	}

	#[TestWith(['sku'])]
	#[TestWith([null])]
	public function testOrdinaryLinksCanReadEachItemFromTheStore(?string $link): void
	{
		[$orders, $session] = $this->fixture($link);
		$products = $orders->products;
		$products->select('name', 'quantity', $products->manufacturer->name->as('maker'));
		$order = $orders->to(stdClass::class)->writable($session)->fetchOne(1);
		$state = $session->representations->trackedOf($order);
		$relation = $state->schema->getRelation('products');
		$store = $session->records();
		$items = $store->follow($state->rootRecord(), $relation->getSourceLinks()[0]->resolveSchema())['members'];
		self::assertCount(2, $items);
		$rows = [];
		foreach ($items as $item) {
			$row = [];
			foreach ($relation->getRelatedSchema()->getPublicFields() as $field) {
				$record = $item;
				foreach ($field->getSourceLinks() as $step) {
					$next = $store->follow($record, $step->resolveSchema())['members'];
					self::assertCount(1, $next, $step->getName());
					$record = $next[0];
				}
				$row[$field->getPath()] = $record->get($field->getFieldName());
			}
			$rows[] = $row;
		}
		self::assertSame(array_map('get_object_vars', $order->products), $rows);
	}

	public function testUnkeyedItemsHaveOnlyDistinctDestinationIdentity(): void
	{
		[$orders, $session] = $this->fixture(keyed: false);
		$orders->products->select('name');
		self::assertSame([['name' => 'Keyboard']], $orders->fetchOne(1)['products']);
		$page = $orders->copy();
		$page->products->offset(1)->limit(1);
		self::assertSame([], $page->fetchOne(1)['products']);
		$order = $orders->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertNull($session->representations->trackedOf($order->products[0])->occurrence);
	}

	public function testNestedSelectionWithoutProductScalarsStillBindsBothIdentities(): void
	{
		[$orders, $session] = $this->fixture();
		$orders->products->manufacturer->select('name');
		$rows = $orders->fetchOne(1)['products'];
		self::assertSame(array_fill(0, 2, ['manufacturer' => ['name' => 'Acme']]), $rows);
		$order = $orders->to(stdClass::class)->writable($session)->fetchOne(1);
		$state = $session->representations->trackedOf($order->products[1]);
		self::assertSame(2, $state->occurrence->get('slot'));
		self::assertSame(10, $state->rootRecord()->get('id'));
	}

	public function testJoiningSeveralPricesDoesNotDuplicateAnItemOrConsumeItsPage(): void
	{
		[$orders] = $this->fixture();
		$products = $orders->products;
		$products->select('name')->orderBy($products->prices->amount->asc());
		self::assertCount(2, $orders->fetchOne(1)['products']);
		$products->select('quantity')->offset(1)->limit(1);
		self::assertSame([['quantity' => 5]], $orders->fetchOne(1)['products']);
		$products->select('name')->offset(2);
		self::assertSame([], $orders->fetchOne(1)['products']);
	}

	public function testSelfRelationAliasesUseIndependentItemsAndTargetLinks(): void
	{
		$defs = new Definitions();
		$products = $defs->collection('products')->primaryKey('id');
		$products->field('id', 'int');
		$products->field('name', 'string');
		$parts = $defs->collection('parts')->primaryKey('assembly', 'component', 'slot');
		foreach (['assembly', 'component', 'slot', 'quantity'] as $field) {
			$parts->field($field, 'int');
		}
		$parts->belongsTo('parent', 'products')->innerKey('assembly')->outerKey('id');
		$parts->belongsTo('part', 'products')->innerKey('component')->outerKey('id');
		$products->manyToMany('components', 'products')->innerKey('id')->outerKey('id')
			->through('parts')->innerKey('assembly')->outerKey('component')->expose('quantity');
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql('CREATE TABLE parts (assembly INTEGER, component INTEGER, slot INTEGER, quantity INTEGER)');
		$db->sql("INSERT INTO products VALUES (10,'Keyboard'), (11,'Key')");
		$db->sql('INSERT INTO parts VALUES (10,11,1,2), (10,11,2,5)');
		$query = DataRuntime::fromDatabase($db)->query($defs->build()->getCollection('products'));
		$first = $query->relation('components', 'first');
		$last = $query->relation('components', 'last');
		$first->select('name', 'quantity')->limit(1);
		$last->select('name', $last->quantity->as('line.qty'))->offset(1)->limit(1);
		$row = $query->copy()->fetchOne(10);
		self::assertSame([['name' => 'Key', 'quantity' => 2]], $row['first']);
		self::assertSame([['name' => 'Key', 'line.qty' => 5]], $row['last']);
	}

	public function testDefaultsAndReopeningLeaveOriginalItemPolicyIntact(): void
	{
		[$orders, , $db] = $this->fixture();
		$orders->products->load();
		$schema = $orders->projection();
		$item = $schema->getRelation('products')->getRelatedSchema();
		self::assertSame(['product'], $item->getRepresentedPath());
		self::assertSame(['id', 'name', 'manufacturerId'], $item->getPublicScalarPaths());
		self::assertFalse($item->hasField('quantity'));
		self::assertSame('order_items', $item->getSource([])->getCollection()->getName());
		self::assertSame([10, 10], array_column($orders->fetchOne(1)['products'], 'id'));
		$reopened = DataRuntime::fromDatabase($db)->query($schema);
		$reopened->products->select('quantity');
		self::assertFalse($reopened->projection()->getRelation('products')->getRelatedSchema()->getField('quantity')->isWritable());
		self::assertSame([2, 5], array_column($reopened->fetchOne(1)['products'], 'quantity'));
		self::assertFalse($item->hasField('quantity'));
	}

	public function testExplicitFlatProductProjectionReopensWithoutExposingTheItem(): void
	{
		[$orders, , $db] = $this->fixture('sku');
		$orders->select($orders->id, $orders->products->name->as('productName'));
		$schema = $orders->projection();
		self::assertSame(['products', 'sku'], $schema->getField('productName')->getSourcePath());
		$query = DataRuntime::fromDatabase($db)->query($schema);
		self::assertSame($orders->fetchAll(), $query->fetchAll());
	}

	private function fixture(?string $link = 'product', bool $writable = false, bool $keyed = true): array
	{
		$defs = new Definitions();
		$orders = $defs->collection('orders')->primaryKey('id');
		$orders->field('id', 'int');
		$products = $defs->collection('products')->primaryKey('id');
		$products->field('id', 'int');
		$products->field('name', 'string');
		$products->field('manufacturerId', 'int')->column('maker_id');
		$products->belongsTo('manufacturer', 'manufacturers')->innerKey('manufacturerId')->outerKey('id');
		$prices = $defs->collection('prices')->primaryKey('id');
		$prices->field('id', 'int');
		$prices->field('productId', 'int')->column('product_id');
		$prices->field('amount', 'int');
		$products->hasMany('prices', 'prices')->innerKey('id')->outerKey('productId');
		$makers = $defs->collection('manufacturers')->primaryKey('id');
		$makers->field('id', 'int');
		$makers->field('name', 'string');
		$items = $defs->collection('order_items');
		$items->field('orderId', 'int')->column('order_id');
		$items->field('productId', 'int')->column('product_id');
		$items->field('slot', 'int');
		$items->field('quantity', 'int')->column('qty');
		if ($link !== null) {
			$items->belongsTo($link, 'products')->innerKey('productId')->outerKey('id');
		}
		$through = $orders->manyToMany('products', 'products')->innerKey('id')->outerKey('id')
			->through('order_items')->innerKey('orderId')->outerKey('productId');
		if ($keyed) {
			$items->primaryKey('orderId', 'productId', 'slot');
			$through->expose('quantity', writable: $writable);
		}
		$registry = $defs->build();
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, maker_id INTEGER)');
		$db->sql('CREATE TABLE manufacturers (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql('CREATE TABLE order_items (order_id INTEGER, product_id INTEGER, slot INTEGER, qty INTEGER' . ($keyed ? ', PRIMARY KEY(order_id,product_id,slot)' : '') . ')');
		$db->sql('CREATE TABLE prices (id INTEGER PRIMARY KEY, product_id INTEGER, amount INTEGER)');
		$db->sql('INSERT INTO prices VALUES (1,10,100), (2,10,140)');
		$db->sql('INSERT INTO orders VALUES (1), (2)');
		$db->sql("INSERT INTO products VALUES (10,'Keyboard',20)");
		$db->sql("INSERT INTO manufacturers VALUES (20,'Acme')");
		$db->sql('INSERT INTO order_items VALUES (1,10,1,2), (1,10,2,5), (2,10,1,8)');
		$session = new Session($db, $registry);

		return [$session->query($registry->getCollection('orders')), $session, $db];
	}
}

final class OrderDto
{
	public int $id;
	#[MapCollection(ProductDto::class)]
	public array $products;
}

final class ProductDto
{
	public string $name;
	public int $quantity;
	#[MapFrom('manufacturer.name')]
	public string $maker;
}
