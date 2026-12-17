<?php

declare(strict_types=1);

namespace Benchmarks\ON\Data\Definition;

use ON\Data\Definition\Interface\DropdownInterface;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Definition\Registry;
use RuntimeException;

final class RegistryBenchmarkRunner
{
	private const int SAMPLES = 9;

	/** @return array<string, mixed> */
	public function run(int $modules): array
	{
		$definitions = DefinitionSchemaFixture::declare($modules);
		$registry = $definitions->build();
		$file = tempnam(sys_get_temp_dir(), 'ondata-bench-');
		if ($file === false) {
			throw new RuntimeException('Could not create temporary cache file.');
		}

		try {
			$source = self::renderCachePhp($registry->toArray());
			if (file_put_contents($file, $source) !== strlen($source)) {
				throw new RuntimeException('Could not write cache file.');
			}

			// A real PHP cache round-trip breaks references into the live definition graph.
			$data = require $file;
			DefinitionSchemaFixture::assertDetached($data);
			if ($data !== $registry->toArray() || count($data['collections']) !== 6 * $modules) {
				throw new RuntimeException('Unexpected cached schema.');
			}

			$target = DefinitionSchemaFixture::firstAccessTarget($modules);
			$targets = DefinitionSchemaFixture::repeatedLookupTargets($modules);
			$count = count($targets);
			$hot = Registry::fromArray($data);
			foreach ($targets as $lookup) {
				self::probeHotLookup($hot, $lookup);
			}

			$stages = [
				'author_build' => self::measure(static fn () => DefinitionSchemaFixture::author($modules)),
				'rebuild' => self::measure(static fn () => $definitions->build()),
				'export_array' => self::measure($registry->toArray(...)),
				'cache_generate' => self::measure(static fn () => self::renderCachePhp($data)),
				'cache_load' => self::measure(static fn () => require $file),
				'restore_warm' => self::measure(static fn () => Registry::fromArray($data), 100),
				'first_access' => self::measure(
					static fn (int $i, array $fresh) => self::probeFirstAccess($fresh[$i], $target),
					20,
					static fn (int $size) => array_map(static fn () => Registry::fromArray($data), range(1, $size)),
				),
				'repeated_lookup' => self::measure(
					static fn (int $i) => self::probeHotLookup($hot, $targets[$i % $count]),
					1000,
				),
			];
			DefinitionSchemaFixture::assertDetached($data);

			return [
				'collections' => count($data['collections']),
				'fields' => array_sum(array_map(static fn (array $collection): int => count($collection['fields'] ?? []), $data['collections'])),
				'relations' => array_sum(array_map(static fn (array $collection): int => count($collection['relations'] ?? []), $data['collections'])),
				'cache_bytes' => strlen($source),
				'cached_by_opcache' => function_exists('opcache_is_script_cached') && opcache_is_script_cached($file),
				'stages' => $stages,
			];
		} finally {
			unlink($file);
		}
	}

	/** @return array{median_us: float, peak_delta_bytes: int, retained_bytes: int} */
	private static function measure(callable $operation, int $batch = 1, ?callable $prepare = null): array
	{
		// Warm classes and caches before measuring a single operation with its result still live.
		$operation(0, $prepare ? $prepare(1) : []);
		$input = $prepare ? $prepare(1) : [];
		gc_collect_cycles();
		memory_reset_peak_usage();
		$before = memory_get_usage();
		$result = $operation(0, $input);
		$retained = memory_get_usage() - $before;
		$peak = memory_get_peak_usage() - $before;
		unset($result, $input);

		$samples = [];
		for ($sample = 0; $sample < self::SAMPLES; $sample++) {
			gc_collect_cycles();
			$input = $prepare ? $prepare($batch) : [];
			$start = hrtime(true);
			for ($i = 0; $i < $batch; $i++) {
				$result = $operation($i, $input);
			}
			$samples[] = (hrtime(true) - $start) / 1000 / $batch;
			unset($result, $input);
		}
		gc_collect_cycles();
		sort($samples);

		return [
			'median_us' => round($samples[intdiv(self::SAMPLES, 2)], 3),
			'peak_delta_bytes' => $peak,
			'retained_bytes' => $retained,
		];
	}

	private static function probeFirstAccess(Registry $registry, LookupTarget $target): int
	{
		$collection = $registry->getCollection($target->collection);
		if ($collection === null) {
			throw new RuntimeException(sprintf("Missing collection '%s'.", $target->collection));
		}

		$field = $collection->getField($target->field);
		if ($field === null) {
			throw new RuntimeException(sprintf("Missing field '%s.%s'.", $target->collection, $target->field));
		}

		return strlen($field->getType())
			+ strlen($field->getColumn())
			+ ($field->isNullable() ? 1 : 0);
	}

	private static function probeHotLookup(Registry $registry, LookupTarget $target): int
	{
		$collection = $registry->getCollection($target->collection);
		if ($collection === null) {
			throw new RuntimeException(sprintf("Missing collection '%s'.", $target->collection));
		}

		$field = $collection->getField($target->field);
		if ($field === null) {
			throw new RuntimeException(sprintf("Missing field '%s.%s'.", $target->collection, $target->field));
		}

		$relation = $collection->getRelation($target->relation);
		if ($relation === null) {
			throw new RuntimeException(sprintf("Missing relation '%s.%s'.", $target->collection, $target->relation));
		}

		$sink = strlen($collection->getTable())
			+ count($collection->getPrimaryKey())
			+ strlen($field->getType())
			+ strlen($field->getColumn())
			+ ($field->isNullable() ? 1 : 0)
			+ strlen($relation->getCollectionName())
			+ count($relation->getInnerKeys())
			+ strlen((string) $collection->getMetadata('domain'));

		if ($target->hasUiPlugin) {
			$ui = $field->getPlugin(UiDefinitionPlugin::class);
			if ($ui === null) {
				throw new RuntimeException(sprintf("Missing UiDefinitionPlugin on '%s.%s'.", $target->collection, $target->field));
			}

			$interface = $ui->getInterface();
			$sink += strlen($ui->getDisplay()->getType())
				+ ($interface instanceof DropdownInterface ? count($interface->getChoices()) : 0);
		}

		return $sink;
	}

	/**
	 * @param array<string, mixed> $exported
	 */
	private static function renderCachePhp(array $exported): string
	{
		return "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($exported, true) . ";\n";
	}
}
