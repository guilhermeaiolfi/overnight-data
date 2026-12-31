<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use Countable;
use IteratorAggregate;

/**
 * Read-only contract for a collection's field map.
 *
 * @extends IteratorAggregate<string, FieldInterface>
 */
interface FieldMapInterface extends IteratorAggregate, Countable
{
	public function has(string $name): bool;

	public function get(string $name): FieldInterface;

	/**
	 * @return list<string>
	 */
	public function getNames(): array;

	/**
	 * @param list<string>|null $fields Logical names in the requested order, or null for all.
	 * @return list<string>
	 */
	public function getColumnNames(?array $fields = null): array;

	/** @return list<string> */
	public function getDatabaseGeneratedNames(int $when): array;

	/**
	 * @return array<string, string>
	 */
	public function getFieldNameColumnNameMap(): array;

	public function hasColumn(string $name): bool;

	public function getKeyByColumnName(string $name): string;

	public function getByColumnName(string $name): FieldInterface;
}
