<?php

declare(strict_types=1);

use ON\Data\Definition\Definitions;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Record\RecordStore;
use ON\Database\Database;

require dirname(__DIR__) . '/vendor/autoload.php';

$definitions = new Definitions();
foreach (['items', 'others'] as $name) {
	$collection = $definitions->collection($name)->primaryKey('id')->unique('code')->index('owner');
	$collection->field('id', 'int');
	$collection->field('code', 'string');
	$collection->field('owner', 'int');
}
$definitions->getCollection('others')->hasMany('items', 'items')->innerKey('id')->outerKey('owner');
$registry = $definitions->build();
$items = $registry->getCollection('items');
$others = $registry->getCollection('others');
$database = Database::fromPdo(new PDO('sqlite::memory:'));
$database->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, code TEXT, owner INTEGER)');
$database->sql('CREATE TABLE others (id INTEGER PRIMARY KEY, code TEXT, owner INTEGER)');
$database->sql("WITH RECURSIVE ids(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM ids WHERE i<10000)
	INSERT INTO items SELECT i, 'item-' || i, i % 100 FROM ids");
$database->sql("WITH RECURSIVE ids(i) AS (SELECT 0 UNION ALL SELECT i+1 FROM ids WHERE i<99)
	INSERT INTO others SELECT i, 'owner-' || i, i FROM ids");

foreach (['load', 'load with DTO', 'adopt', 'adopt graph', 'fetchOne writable'] as $operation) {
	$session = new Session($database, $registry);
	$schema = $session->defaultSchemaFor($items);
	$graphQuery = $session->query($others)->select('id');
	$graphQuery->items->select('id', 'code', 'owner');
	$graphSchema = $graphQuery->getRepresentationSchema();
	$fetchQuery = $session->query($items)->to(stdClass::class)->writable($session);
	$objects = [];
	$start = hrtime(true);
	for ($id = 1; $id <= 10000; ++$id) {
		$row = ['id' => $id, 'code' => 'item-' . $id, 'owner' => $id % 100];
		match ($operation) {
			'load' => $session->load($items, $row),
			'load with DTO' => $session->load($items, $row, $objects[] = (object) $row, $schema),
			'adopt' => $session->adopt($objects[] = (object) $row, $schema),
			'adopt graph' => $session->adopt($objects[] = (object) ['id' => $id, 'items' => [(object) $row]], $graphSchema),
			'fetchOne writable' => $objects[] = $fetchQuery->fetchOne($id),
		};
		if ($id === 5000 || $id === 10000) {
			printf("%s (%d rows) %.2f ms\n", $operation, $id, (hrtime(true) - $start) / 1e6);
		}
	}
	if ($operation === 'load') {
		$populated = $session;
	}
}
unset($session, $objects);
gc_collect_cycles();

$store = $populated->recordStore;
$store->ingest($others, ['id' => 1, 'code' => 'other', 'owner' => 1]);
foreach ([$others, $items] as $collection) {
	$before = memory_get_usage();
	$store->transaction(static function (RecordStore $working) use ($collection, $before): void {
		$fork = memory_get_usage();
		$start = hrtime(true);
		$working->ingest($collection, ['id' => 1, 'owner' => 200]);
		$elapsed = hrtime(true) - $start;
		$allocated = memory_get_usage() - $fork;
		printf("%s fork %d B, first write %d B, %.2f ms\n", $collection->getName(), $fork - $before, $allocated, $elapsed / 1e6);
	});
}

$database->sql('UPDATE items SET owner = owner + 1');
$query = $populated->query($items)->to(stdClass::class)->writable($populated);
memory_reset_peak_usage();
$before = memory_get_usage();
$start = hrtime(true);
$rows = $query->fetchAll();
printf(
	"Writable fetch into populated store (%d rows) %.2f ms, peak increase %d B\n",
	count($rows),
	(hrtime(true) - $start) / 1e6,
	memory_get_peak_usage() - $before
);
