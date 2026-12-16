<?php

declare(strict_types=1);

use Benchmarks\ON\Data\Definition\RegistryBenchmarkRunner;

require dirname(__DIR__) . '/vendor/autoload.php';

$runner = new RegistryBenchmarkRunner();
$report = [
	'php' => PHP_VERSION,
	'os' => PHP_OS_FAMILY,
	'small' => $runner->run(1),
	'large' => $runner->run(10),
];

if (in_array('--json', $argv, true)) {
	echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
	exit(0);
}

printf("Registry benchmark on PHP %s (%s)\n", PHP_VERSION, PHP_OS_FAMILY);
foreach (['small', 'large'] as $scale) {
	$result = $report[$scale];
	printf(
		"\n%s  %d collections, %d fields, %d relations, %d cache bytes, OPcache %s\n",
		$scale,
		$result['collections'],
		$result['fields'],
		$result['relations'],
		$result['cache_bytes'],
		$result['cached_by_opcache'] ? 'hit' : 'miss',
	);
	printf("%-18s %14s %16s %14s\n", 'stage', 'median (us)', 'peak delta (B)', 'retained (B)');
	foreach ($result['stages'] as $stage => $metrics) {
		printf("%-18s %14.3f %16d %14d\n", $stage, $metrics['median_us'], $metrics['peak_delta_bytes'], $metrics['retained_bytes']);
	}
}
