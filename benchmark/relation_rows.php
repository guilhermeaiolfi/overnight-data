<?php

declare(strict_types=1);

use ON\Data\Database\Query\SelectExecutor;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Definitions;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Support\ArrayPathExpander;
use ON\Data\Query\Relation\LoadBranch;
use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\SelectQuery;
use ON\Database\Database;

require dirname(__DIR__) . '/vendor/autoload.php';

// php benchmark/relation_rows.php [--sample]
// Split uses the current loader plan. Planned parses trusted dotted aliases once per
// statement. Expand runs the mapper's general expander. Map and batch use its public API.

// Run both projections against SQLite. Only time extraction from the resulting PHP rows.
final class RelationRowProbe implements QueryExecutorInterface
{
	public LoadRuntime $runtime;
	public array $batches = [];

	public function __construct(private SelectExecutor $executor)
	{
	}

	public function fetchAll(SelectQuery $query): array
	{
		$original = $this->executor->fetchAll($query);
		$copy = $query->copy();
		$selections = $copy->getSelections();
		$items = $selections->getAll();
		$selections->clear();

		// Inspect the prepared plan without adding benchmark hooks to LoadRuntime.
		$root = (new ReflectionProperty(LoadRuntime::class, 'rootBranch'))->getValue($this->runtime);
		$plan = [];
		$levels = [$root];
		for ($i = 0; $i < count($levels); ++$i) {
			$level = $levels[$i];
			array_push($levels, ...$level->getChildren());
			foreach ($level->getColumns() as $field => $alias) {
				$plan[$alias] = [$i, $field];
			}
		}
		$branches = $paths = [];
		foreach ($items as $item) {
			$expression = $item->getExpression();
			$alias = $expression->getAlias();
			[$index, $field] = $plan[$alias] ?? throw new RuntimeException("Unmapped $alias");
			$branch = 'b' . $index;
			$branches[$branch] = $levels[$index];
			$paths[$alias] = [$branch, $field];
			$selections->add($expression->getExpression()->as("$branch.$field"));
		}
		$dotted = $this->executor->fetchAll($copy);
		checkSame(count($original), count($dotted), 'SQL row count');
		$compiled = compilePaths($dotted);
		$this->batches[] = [$original, $dotted, $branches, $compiled];
		$batch = map($dotted)->collection()->shallow()->to([]);
		checkSame(count($original), count($batch), 'collection size');

		// Adapt the expanded data to the existing loader input for the end-to-end check.
		$rows = [];
		foreach ($dotted as $index => $row) {
			$expanded = map($row)->shallow()->to([]);
			checkSame($expanded, $batch[$index], 'collection mapping');
			checkSame(splitBranches($original[$index], $branches), $expanded, 'branch fields');
			checkSame($expanded, ArrayPathExpander::expand($row), 'direct expansion');
			checkSame($expanded, plannedBranches($row, $compiled), 'planned extraction');
			$flat = [];
			foreach ($paths as $alias => [$branch, $field]) {
				$flat[$alias] = $expanded[$branch][$field];
			}
			$rows[] = $flat;
		}

		return $rows;
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		throw new LogicException('Expected fetchAll');
	}

	public function iterate(SelectQuery $query): iterable
	{
		throw new LogicException('Expected fetchAll');
	}
}

function checkSame(mixed $expected, mixed $actual, string $name): void
{
	if ($expected !== $actual) {
		throw new RuntimeException("$name mismatch: " . substr(json_encode([$expected, $actual], JSON_THROW_ON_ERROR), 0, 500));
	}
}

/** @param array<string, LoadBranch> $branches */
function splitBranches(array $row, array $branches): array
{
	$result = [];
	foreach ($branches as $key => $branch) {
		[$result[$key], $extras] = $branch->getFetchMapping()->splitRow($branch, $row);
		if ($extras !== []) {
			throw new LogicException('This fixture only compares logical fields.');
		}
	}

	return $result;
}

// Lower bound for the fixture's two-segment, unique, trusted aliases.
function compilePaths(array $rows): array
{
	$paths = [];
	foreach (array_keys($rows[0] ?? []) as $alias) {
		$paths[$alias] = explode('.', $alias, 2);
	}

	return $paths;
}

function plannedBranches(array $row, array $paths): array
{
	$result = [];
	foreach ($paths as $alias => [$branch, $field]) {
		if (! array_key_exists($alias, $row)) {
			throw new RuntimeException("Missing $alias");
		}
		$result[$branch][$field] = $row[$alias];
	}

	return $result;
}

function measureRows(string $case, array $batches): void
{
	$counts = array_map(static fn ($batch) => count($batch[1]), $batches);
	$cells = 0;
	foreach ($batches as [, $rows]) {
		$cells += count($rows) * count($rows[0] ?? []);
	}
	$methods = [
		'split' => static fn ($row, $branches, $paths) => splitBranches($row, $branches),
		'planned' => static fn ($row, $branches, $paths) => plannedBranches($row, $paths),
		'expand' => static fn ($row, $branches, $paths) => ArrayPathExpander::expand($row),
		'map' => static fn ($row, $branches, $paths) => map($row)->shallow()->to([]),
		'batch' => static fn ($rows) => map($rows)->collection()->shallow()->to([]),
	];
	$columns = array_keys($methods);
	if ($batches[0][0] === null) {
		unset($methods['split']);
	}
	$samples = [];
	for ($round = -2; $round < 11; ++$round) {
		foreach ($methods as $name => $extract) {
			$useDots = $name !== 'split';
			$start = hrtime(true);
			foreach ($batches as [$original, $dotted, $branches, $paths]) {
				if ($name === 'batch') {
					$extract($dotted);

					continue;
				}
				foreach ($useDots ? $dotted : $original as $row) {
					$extract($row, $branches, $paths);
				}
			}
			$elapsed = hrtime(true) - $start;
			if ($round >= 0) {
				$samples[$name][] = $elapsed / 1e6;
			}
		}
		$first = array_key_first($methods);
		$methods[$first] = array_shift($methods);
	}
	printf("%-22s %-26s %5d %6d", $case, implode('+', $counts), array_sum($counts), $cells);
	foreach ($columns as $name) {
		if (! isset($samples[$name])) {
			printf(" %9s", '-');

			continue;
		}
		sort($samples[$name]);
		printf(" %9.3f", $samples[$name][5]);
	}
	echo PHP_EOL;
}

// Standalone SQL experiment. HasMany and M2M do not support joined collection loading.
function wideJoin(Database $db, bool $filtered, array $expected): void
{
	$customer = $filtered ? 'AND c.id>8' : '';
	$receipt = $filtered ? 'AND r.amount>1000' : '';
	$note = $filtered ? 'AND n.score>2' : '';
	$item = $filtered ? 'AND i.qty>1' : '';
	$rows = $db->fetchAll(<<<SQL
		SELECT o.id AS "orders.id", o.customer_id AS "orders.customerId",
			c.id AS "customer.id", c.name AS "customer.name",
			r.id AS "receipt.id", r.order_id AS "receipt.orderId", r.amount AS "receipt.amount",
			n.id AS "note.id", n.order_id AS "note.orderId", n.score AS "note.score",
			i.order_id AS "item.orderId", i.product_id AS "item.productId", i.slot AS "item.slot", i.qty AS "item.quantity",
			p.id AS "product.id", p.name AS "product.name"
		FROM orders o
		LEFT JOIN customers c ON c.id=o.customer_id $customer
		LEFT JOIN receipts r ON r.order_id=o.id $receipt
		LEFT JOIN notes n ON n.order_id=o.id $note
		LEFT JOIN items i ON i.order_id=o.id $item
		LEFT JOIN products p ON p.id=i.product_id
		ORDER BY o.id, n.score, i.qty
		SQL);
	$paths = compilePaths($rows);
	$orders = [];
	$batch = map($rows)->collection()->shallow()->to([]);
	foreach ($rows as $index => $row) {
		$data = map($row)->shallow()->to([]);
		checkSame($batch[$index], $data, 'wide collection mapping');
		checkSame(plannedBranches($row, $paths), $data, 'wide row');
		checkSame(ArrayPathExpander::expand($row), $data, 'wide expansion');
		$id = $data['orders']['id'];
		$orders[$id] ??= [
			'id' => $id,
			'customer' => $data['customer']['id'] === null ? null : ['name' => $data['customer']['name']],
			'receipt' => $data['receipt']['id'] === null ? null : ['amount' => $data['receipt']['amount']],
			'notes' => [],
			'products' => [],
		];
		// Collapse the sibling cross product. Two slots can identify different items of the same product.
		if ($data['note']['id'] !== null) {
			$orders[$id]['notes'][$data['note']['id']] = ['score' => $data['note']['score']];
		}
		$link = $data['item'];
		if ($link['orderId'] !== null) {
			$key = $link['productId'] . '/' . $link['slot'];
			$orders[$id]['products'][$key] = ['name' => $data['product']['name'], 'line.units' => $link['quantity']];
		}
	}
	foreach ($orders as $id => $order) {
		$orders[$id]['notes'] = array_values($order['notes']);
		$orders[$id]['products'] = array_values($order['products']);
	}
	checkSame($expected, array_values($orders), 'folded join');
	measureRows($filtered ? 'wide SQL filtered' : 'wide SQL', [[null, $rows, [], $paths]]);
}

$defs = new Definitions();
$orders = $defs->collection('orders')->primaryKey('id');
$orders->field('id', 'int');
$orders->field('customerId', 'int')->column('customer_id')->nullable(true);
$orders->belongsTo('customer', 'customers')->innerKey('customerId')->outerKey('id')->nullable(true);
$orders->hasOne('receipt', 'receipts')->innerKey('id')->outerKey('orderId')->nullable(true);
$orders->hasMany('notes', 'notes')->innerKey('id')->outerKey('orderId');
$customers = $defs->collection('customers')->primaryKey('id');
$customers->field('id', 'int');
$customers->field('name', 'string');
$receipts = $defs->collection('receipts')->primaryKey('id');
$receipts->field('id', 'int');
$receipts->field('orderId', 'int')->column('order_id');
$receipts->field('amount', 'int')->nullable(true);
$notes = $defs->collection('notes')->primaryKey('id');
$notes->field('id', 'int');
$notes->field('orderId', 'int')->column('order_id');
$notes->field('score', 'int');
$products = $defs->collection('products')->primaryKey('id');
$products->field('id', 'int');
$products->field('name', 'string');
$items = $defs->collection('items')->primaryKey('orderId', 'productId', 'slot');
$items->field('orderId', 'int')->column('order_id');
$items->field('productId', 'int')->column('product_id');
$items->field('slot', 'int');
$items->field('quantity', 'int')->column('qty');
$orders->manyToMany('products', 'products')->innerKey('id')->outerKey('id')
	->through('items')->innerKey('orderId')->outerKey('productId')->expose('quantity');
$registry = $defs->build();

$db = Database::fromPdo(new PDO('sqlite::memory:'));
$db->sql('CREATE TABLE orders (id INTEGER PRIMARY KEY, customer_id INTEGER)');
$db->sql('CREATE TABLE customers (id INTEGER PRIMARY KEY, name TEXT)');
$db->sql('CREATE TABLE receipts (id INTEGER PRIMARY KEY, order_id INTEGER UNIQUE, amount INTEGER)');
$db->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY, order_id INTEGER, score INTEGER)');
$db->sql('CREATE TABLE items (order_id INTEGER, product_id INTEGER, slot INTEGER, qty INTEGER, PRIMARY KEY(order_id, product_id, slot))');
$db->sql('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT)');
$db->sql('WITH RECURSIVE ids(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM ids WHERE i<200)
	INSERT INTO orders SELECT i, CASE WHEN i%10<>0 THEN 1+i%17 END FROM ids');
$db->sql("INSERT INTO customers SELECT id, 'User ' || id FROM orders WHERE id<=17");
$db->sql('INSERT INTO receipts SELECT id+500, id, CASE WHEN id%7<>0 THEN id*10 END FROM orders WHERE id%4<>0');
$db->sql('WITH scores(s) AS (VALUES(1),(2),(3),(4))
	INSERT INTO notes SELECT id*10+s, id, s FROM orders CROSS JOIN scores WHERE id%5<>0');
$db->sql("INSERT INTO products VALUES (1,'Tea'), (2,'Coffee')");
$db->sql('WITH slots(product,slot,qty) AS (VALUES(1,1,2),(1,2,5),(2,1,1))
	INSERT INTO items SELECT id, product, slot, qty FROM orders CROSS JOIN slots WHERE id%4<>0');

$executor = new SelectExecutor($db);
printf("PHP %s, SQLite %s. Median ms per result, 2 warmups, 11 samples.\n", PHP_VERSION, $db->fetchOne('SELECT sqlite_version() AS version')['version']);
echo "Case                   Rows per SQL statement      Rows  Cells     split   planned    expand       map     batch\n";
foreach (['customer', 'receipt', 'notes', 'products', 'mixed'] as $case) {
	foreach ([false, true] as $filtered) {
		$query = new SelectQuery($registry->getCollection('orders'), $executor);
		$query->select('id')->orderBy($query->id->asc());
		if ($case === 'customer' || $case === 'mixed') {
			$query->customer->select('name');
			if ($filtered) {
				$query->customer->where($query->customer->id->gt(8));
			}
		}
		if ($case === 'receipt' || $case === 'mixed') {
			$query->receipt->select('amount');
			if ($filtered) {
				$query->receipt->where($query->receipt->amount->gt(1000));
			}
		}
		if ($case === 'notes' || $case === 'mixed') {
			$query->notes->select('score')->orderBy($query->notes->score->asc());
			if ($filtered) {
				$query->notes->where($query->notes->score->gt(2));
			}
		}
		if ($case === 'products' || $case === 'mixed') {
			$query->products->select('name', $query->products->quantity->as('line.units'))->orderBy($query->products->quantity->asc());
			if ($filtered) {
				$query->products->where($query->products->quantity->gt(1));
			}
		}
		$name = $case . ($filtered ? ' filtered' : '');
		$expected = $query->fetchAll();
		$probe = new RelationRowProbe($executor);
		$probe->runtime = new LoadRuntime($query, $probe, $query->projection());
		$actual = $probe->runtime->fetchAll();
		checkSame(range(1, 200), array_column($actual, 'id'), "$name roots");
		checkSame($expected, $actual, "$name nested result");
		measureRows($name, $probe->batches);
		if ($case === 'mixed') {
			wideJoin($db, $filtered, $expected);
			if (in_array('--sample', $argv, true)) {
				$sample = [];
				foreach ($probe->batches as [, $dotted]) {
					$row = $dotted[0] ?? null;
					$sample[] = [$row, $row === null ? null : map($row)->shallow()->to([])];
				}
				echo json_encode(['first rows and expansions' => $sample, 'first order' => $actual[0]], JSON_THROW_ON_ERROR), PHP_EOL;
			}
		}
	}
}
