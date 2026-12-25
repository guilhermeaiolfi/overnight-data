<?php

declare(strict_types=1);

use ON\Data\Definition\Definitions;
use ON\Data\Mapper\Attribute\MapCollection;
use ON\Data\ORM\Persistence\Session;
use ON\Database\Database;

// Run with an optional archived src/ directory to compare the same workload and vendor tree.
$loader = require dirname(__DIR__) . '/vendor/autoload.php';
if (isset($argv[1])) {
	if (! is_file($argv[1] . '/Query/SelectQuery.php')) {
		throw new InvalidArgumentException('Expected the baseline src directory.');
	}
	$loader->setPsr4('ON\\Data\\', $argv[1]);
}

final class BenchOrder
{
	public int $id;
	#[MapCollection(BenchProduct::class)]
	public array $products;
}

final class BenchProduct
{
	public string $name;
	public int $quantity;
	public BenchManufacturer $manufacturer;
	#[MapCollection(BenchPrice::class)]
	public array $prices;
}

final class BenchManufacturer
{
	public string $name;
}

final class BenchPrice
{
	public int $amount;
}

$defs = new Definitions();
$orders = $defs->collection('orders')->primaryKey('id');
$orders->field('id', 'int');
$products = $defs->collection('products')->primaryKey('id');
$products->field('id', 'int');
$products->field('name', 'string');
$products->field('slot', 'int');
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

$items->belongsTo('product', 'products')->innerKey('productId')->outerKey('id');
$through = $orders->manyToMany('products', 'products')->innerKey('id')->outerKey('id')
	->through('order_items')->innerKey('orderId')->outerKey('productId');

$items->primaryKey('orderId', 'productId', 'slot');
$through->expose('quantity', writable: true);
$registry = $defs->build();
$pdo = new class ('sqlite::memory:') extends PDO {
	public int $prepared = 0;

	public function prepare(string $query, array $options = []): PDOStatement|false
	{
		++$this->prepared;

		return parent::prepare($query, $options);
	}
};
$db = Database::fromPdo($pdo);
$db->sql('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
$db->sql('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, maker_id INTEGER, slot INTEGER)');
$db->sql('CREATE TABLE manufacturers (id INTEGER PRIMARY KEY, name TEXT)');
$db->sql('CREATE TABLE order_items (order_id INTEGER, product_id INTEGER, slot INTEGER DEFAULT 3, qty INTEGER, PRIMARY KEY(order_id,product_id,slot))');
$db->sql('CREATE TABLE prices (id INTEGER PRIMARY KEY, product_id INTEGER, amount INTEGER)');
$db->sql('INSERT INTO prices VALUES (1,10,100), (2,10,140)');
$db->sql('INSERT INTO orders VALUES (1), (2)');
$db->sql("INSERT INTO products VALUES (10,'Keyboard',20,7)");
$db->sql("INSERT INTO manufacturers VALUES (20,'Acme')");
$db->sql('INSERT INTO order_items VALUES (1,10,1,2), (1,10,2,5), (2,10,1,8)');

$db->sql('WITH RECURSIVE ids(i) AS (VALUES(3) UNION ALL SELECT i+1 FROM ids WHERE i<201) INSERT INTO orders SELECT i FROM ids');
$db->sql('INSERT INTO order_items SELECT id,10,1,2 FROM orders WHERE id>2');
$db->sql('INSERT INTO order_items SELECT id,10,2,5 FROM orders WHERE id>1');
foreach (['array', 'object', 'dto', 'writable'] as $mode) {
	$times = $peaks = [];
	for ($i = -3; $i < 21; ++$i) {
		unset($rows, $session, $query);
		gc_collect_cycles();
		$session = new Session($db, $registry);
		$query = $session->query($registry->getCollection('orders'))->select('id');
		$query->products->select('name', 'quantity')->manufacturer->select('name');
		$query->products->prices->select('amount')->separate();
		if ($mode !== 'array') {
			$query->to($mode === 'object' ? stdClass::class : BenchOrder::class);
		}
		if ($mode === 'writable') {
			$query->writable($session);
		}
		$pdo->prepared = 0;
		memory_reset_peak_usage();
		$base = memory_get_usage();
		$start = hrtime(true);
		$rows = $query->fetchAll();
		if ($i >= 0) {
			$times[] = (hrtime(true) - $start) / 1e6;
			$peaks[] = memory_get_peak_usage() - $base;
		}
		if ($pdo->prepared !== 5 || count($rows) !== 201 || count(array_merge(...array_column($rows, 'products'))) !== 402) {
			throw new RuntimeException('Unexpected result');
		}
	}
	sort($times);
	sort($peaks);
	printf("%s %d queries %.3f ms peak %d bytes\n", $mode, $pdo->prepared, $times[10], max($peaks));
}
