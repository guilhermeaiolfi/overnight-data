<?php

declare(strict_types=1);

// Research for proposal 0006. Run with php benchmark/record_transactions.php.
use ON\Data\Definition\Definitions;
use ON\Data\Record\Record;
use ON\Data\Record\RecordRead;
use ON\Data\Record\RecordStore;

require dirname(__DIR__) . '/vendor/autoload.php';

final class AbortRead extends RuntimeException
{
}

function checkResult(bool $ok): void
{
	if (! $ok) {
		throw new RuntimeException('Unexpected benchmark result.');
	}
}

// Interleave variants. Exclude setup and correctness checks from the measurements.
function measure(string $scenario, array $variants, Closure $sample): void
{
	$results = [];
	for ($i = -2; $i < 11; ++$i) {
		foreach ($variants as $variant) {
			gc_collect_cycles();
			[$ms, $peak] = $sample($variant);
			if ($i >= 0) {
				$results[$variant]['ms'][] = $ms;
				$results[$variant]['peak'][] = $peak;
			}
		}
		$variants[] = array_shift($variants);
	}
	foreach ($results as $variant => $values) {
		sort($values['ms']);
		printf("%-24s %-14s %9.3f ms %9.1f KiB\n", $scenario, $variant, $values['ms'][5], max($values['peak']) / 1024);
	}
}

$definitions = new Definitions();
$items = $definitions->collection('items')->primaryKey('id');
foreach (['id', 'owner', 'price'] as $name) {
	$items->field($name, 'int');
}
$items = $definitions->build()->getCollection('items');
printf("PHP %s, %s, median time / max incremental peak\n", PHP_VERSION, PHP_OS_FAMILY);

// Production store. Direct ingestion has fewer checks than batch publication.
foreach ([[0, 1000], [1000, 1000], [1000, 10], [10000, 10]] as [$size, $writes]) {
	$variants = $writes === 10 ? ['atomic', 'abort'] : ['direct', 'atomic', 'batch', 'abort'];
	measure("store $size + $writes", $variants, static function (string $mode) use ($items, $size, $writes): array {
		$store = new RecordStore();
		$store->findBy($items, ['owner'], [1]);
		for ($id = 1; $id <= $size; ++$id) {
			$store->ingest($items, ['id' => $id, 'owner' => 1, 'price' => 0]);
		}
		$first = $store->findBy($items, ['owner'], [1])[0] ?? null;
		$input = [];
		for ($id = 1; $id <= $writes; ++$id) {
			$input[] = ['id' => $id, 'owner' => 2, 'price' => 1];
		}
		$write = static function () use ($store, $items, $input, $mode): void {
			if ($mode === 'batch') {
				$read = new RecordRead($store);
				foreach ($input as $row) {
					$read->add($items, $row);
				}

				return;
			}
			foreach ($input as $row) {
				$store->ingest($items, $row);
			}
			if ($mode === 'abort') {
				throw new AbortRead();
			}
		};
		memory_reset_peak_usage();
		$base = memory_get_usage();
		$start = hrtime(true);

		try {
			$mode === 'direct' ? $write() : $store->atomic($write);
		} catch (AbortRead) {
		}
		$elapsed = (hrtime(true) - $start) / 1e6;
		$peak = memory_get_peak_usage() - $base;
		$applied = $mode === 'abort' ? 0 : $writes;
		checkResult($store->countCollection($items) === max($size, $applied));
		checkResult(count($store->findBy($items, ['owner'], [2])) === $applied);
		checkResult(count($store->findBy($items, ['owner'], [1])) === max(0, $size - $applied));
		if ($first !== null) {
			checkResult($first === $store->findBy($items, ['id'], [1])[0]);
			checkResult($first->get('price') === (int) ($applied > 0));
		}

		return [$elapsed, $peak];
	});
}

// Isolate the cost of retaining history on existing records. Only price changes.
// No store indexes or keys change. Validate rewind and replay outside the timer.
foreach ([[10000, 1], [100, 100]] as [$count, $passes]) {
	$variants = ['none', 'checkpoint', 'first-row', 'first-field', 'net', 'every-write', 'packed-log'];
	measure("history $count x $passes", $variants, static function (string $mode) use ($items, $count, $passes): array {
		$records = [];
		for ($id = 1; $id <= $count; ++$id) {
			$records[$id] = new Record($items, initialFields: ['id' => $id, 'owner' => 1, 'price' => 0]);
		}
		$before = $after = $events = $log = [];
		memory_reset_peak_usage();
		$base = memory_get_usage();
		$start = hrtime(true);
		for ($price = 1; $price <= $passes; ++$price) {
			foreach ($records as $id => $record) {
				switch ($mode) {
					case 'checkpoint':
						$before[$id] ??= $record->sharedState();

						break;
					case 'first-row':
					case 'net':
						$before[$id] ??= $record->fields();

						break;
					case 'first-field':
						// Lower bound for a fixed, non-null field known to exist on every row.
						$before[$id] ??= $record->get('price');

						break;
					case 'every-write':
						$events[] = [$id, $record->get('price'), $price];

						break;
					case 'packed-log':
						$log[] = $id;
						$log[] = $record->get('price');
						$log[] = $price;

						break;
				}
				$record->confirmValues(['price' => $price]);
			}
		}
		if ($mode === 'net') {
			foreach ($before as $id => $_) {
				$after[$id] = $records[$id]->fields();
			}
		}
		$elapsed = (hrtime(true) - $start) / 1e6;
		$peak = memory_get_peak_usage() - $base;
		foreach ($records as $record) {
			checkResult($record->get('price') === $passes);
		}
		foreach ($before as $id => $state) {
			if ($mode === 'checkpoint') {
				$records[$id]->installState($state);
			} else {
				$records[$id]->confirmValues($mode === 'first-field' ? ['price' => $state] : $state);
			}
		}
		for ($i = count($log) - 3; $i >= 0; $i -= 3) {
			$records[$log[$i]]->confirmValues(['price' => $log[$i + 1]]);
		}
		for ($i = count($events) - 1; $i >= 0; --$i) {
			[$id, $old] = $events[$i];
			$records[$id]->confirmValues(['price' => $old]);
		}
		if ($mode !== 'none') {
			foreach ($records as $record) {
				checkResult($record->get('price') === 0);
			}
		}
		foreach ($after as $id => $state) {
			$records[$id]->confirmValues($state);
		}
		foreach ($events as [$id, , $new]) {
			$records[$id]->confirmValues(['price' => $new]);
		}
		for ($i = 0; $i < count($log); $i += 3) {
			$records[$log[$i]]->confirmValues(['price' => $log[$i + 2]]);
		}
		if ($after !== [] || $events !== [] || $log !== []) {
			foreach ($records as $record) {
				checkResult($record->get('price') === $passes);
			}
		}

		return [$elapsed, $peak];
	});
}
