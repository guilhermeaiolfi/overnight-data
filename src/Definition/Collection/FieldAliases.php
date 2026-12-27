<?php

declare(strict_types=1);

namespace ON\Data\Definition\Collection;

use function array_key_exists;
use function array_keys;
use InvalidArgumentException;
use function is_object;

/**
 * Definition-owned logical alias identity and grouping for fields sharing a storage column.
 *
 * Operates exclusively in logical field space; physical column translation stays separate on {@see CollectionInterface}.
 */
final readonly class FieldAliases
{
	/**
	 * @param array<string, non-empty-list<string>> $groups Logical field name => all logical aliases in its group (canonical representative first).
	 */
	public function __construct(
		private string $collectionName,
		private array $groups = [],
	) {
	}

	public function isEmpty(): bool
	{
		return $this->groups === [];
	}

	/**
	 * Canonical logical representative for a field's alias group.
	 *
	 * Prefers a primary key field when the group contains one, otherwise the first declared field.
	 */
	public function canonical(string $field): string
	{
		return $this->groups[$field][0] ?? $field;
	}

	/**
	 * Normalize an ordered tuple of logical field names to their canonical representatives.
	 *
	 * @param list<string> $fields
	 * @return list<string>
	 */
	public function canonicalTuple(array $fields): array
	{
		if ($this->groups === []) {
			return $fields;
		}

		foreach ($fields as $index => $field) {
			$fields[$index] = $this->groups[$field][0] ?? $field;
		}

		return $fields;
	}

	/**
	 * All logical field names representing the same underlying value as $field.
	 *
	 * @return non-empty-list<string>
	 */
	public function group(string $field): array
	{
		return $this->groups[$field] ?? [$field];
	}

	/**
	 * Deduplicated alias closure of the supplied logical field names.
	 *
	 * @param iterable<string> $fields
	 * @return list<string>
	 */
	public function expandNames(iterable $fields): array
	{
		if ($this->groups === []) {
			$unique = [];
			foreach ($fields as $field) {
				$unique[$field] = true;
			}

			return array_keys($unique);
		}

		$expanded = [];
		foreach ($fields as $field) {
			foreach ($this->groups[$field] ?? [$field] as $alias) {
				$expanded[$alias] = true;
			}
		}

		return array_keys($expanded);
	}

	/**
	 * Expand logical values across every alias in each group, rejecting canonical PHP conflicts.
	 *
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	public function expandValues(array $values): array
	{
		if ($this->groups === []) {
			return $values;
		}

		foreach ($values as $name => $value) {
			foreach ($this->groups[$name] ?? [] as $alias) {
				if (array_key_exists($alias, $values)) {
					if (! self::valuesEqual($values[$alias], $value)) {
						throw new InvalidArgumentException("Conflicting aliases '{$name}' and '{$alias}' on '{$this->collectionName}'.");
					}

					continue;
				}
				$values[$alias] = $value;
			}
		}

		return $values;
	}

	/**
	 * Canonical PHP equality for shared-value alias checks.
	 */
	public static function valuesEqual(mixed $left, mixed $right): bool
	{
		return $left === $right || (is_object($left) && is_object($right) && $left == $right);
	}
}
