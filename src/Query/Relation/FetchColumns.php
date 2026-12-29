<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Mapper\Support\CompiledArrayPaths;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\Exception\RelationLoaderException;

/** @internal One branch's destinations within a potentially shared SQL row. */
final class FetchColumns
{
	/** @var array<string, string> Logical field to SQL alias. */
	private array $fields = [];

	/** @var array<string, string> Schema path to SQL alias. Several paths can share a column. */
	private array $projections = [];

	/** @var array<string, string> Private source+field slot to SQL alias for flat computed inputs. */
	private array $privateSlots = [];

	private ?CompiledArrayPaths $plan = null;
	private int $width = 0;

	/** @return array<string, string> */
	public function getFields(): array
	{
		return $this->fields;
	}

	public function bindField(string $name, string $alias): string
	{
		$this->plan = null;

		return $this->fields[$name] = $alias;
	}

	public function project(string $path, string $alias): void
	{
		$this->projections[$path] = $alias;
		$this->plan = null;
	}

	public function getProjectionAlias(string $path): ?string
	{
		return $this->projections[$path] ?? null;
	}

	public function projectPrivate(string $sourceKey, string $fieldName, string $alias): void
	{
		$this->privateSlots[$sourceKey . "\0" . $fieldName] = $alias;
		$this->plan = null;
	}

	public function getPrivateAlias(string $sourceKey, string $fieldName): ?string
	{
		return $this->privateSlots[$sourceKey . "\0" . $fieldName] ?? null;
	}

	/** @return array{array, array} Logical fields and projection values present on a sparse row. */
	public function extract(array $row): array
	{
		$values = ($this->plan ??= $this->compile())->expand($row);

		return $this->projections === [] && $this->privateSlots === []
			? [$values, []]
			: [$values[0] ?? [], $values[1] ?? []];
	}

	/** @return array{array, array} Loaders require every planned column, even when nullable. */
	public function extractRequired(array $row): array
	{
		$result = $this->extract($row);
		if (count($result[0]) + count($result[1]) === $this->width) {
			return $result;
		}

		foreach ([$this->fields, $this->projections, $this->privateSlots] as $columns) {
			foreach ($columns as $name => $alias) {
				if (! array_key_exists($alias, $row)) {
					throw LoadRuntimeException::missingRecordField((string) $name);
				}
			}
		}

		return $result;
	}

	/** @return array{array, array}|null */
	public function extractMappedRow(array $row, CollectionInterface $collection, bool $joined, string $label): ?array
	{
		[$values, $extras] = $this->extractRequired($row);
		if ($collection->hasPrimaryKey()) {
			$nulls = 0;
			$key = $collection->getPrimaryKey();
			foreach ($key as $field) {
				if (! array_key_exists($field, $values)) {
					throw LoadRuntimeException::missingRecordField($field);
				}
				if ($values[$field] === null) {
					++$nulls;
				}
			}
			if ($nulls === count($key) && $joined) {
				return null;
			}
			if ($nulls > 0) {
				throw new RelationLoaderException("Incomplete identity for {$label}.");
			}
		} elseif ($joined && array_filter($values, static fn ($value) => $value !== null) === []) {
			return null;
		}

		return [$values, $extras];
	}

	private function compile(): CompiledArrayPaths
	{
		$hasExtras = $this->projections !== [] || $this->privateSlots !== [];
		$paths = [];
		foreach ($this->fields as $name => $alias) {
			$paths[$alias] = $hasExtras ? [0, $name] : [$name];
		}
		foreach ($this->projections as $alias) {
			$paths[$alias] = [1, $alias];
		}
		foreach ($this->privateSlots as $alias) {
			$paths[$alias] = [1, $alias];
		}
		$this->width = count($paths);

		return new CompiledArrayPaths($paths);
	}
}
