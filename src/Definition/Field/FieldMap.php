<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Exception\FieldException;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\Registry;
use ON\Data\Support\DefinitionNode;
use Traversable;

/**
 * Structurally read-only map of collection fields with lazy runtime restoration.
 *
 * @implements IteratorAggregate<string, FieldInterface>
 */
class FieldMap implements IteratorAggregate, Countable
{
	/**
	 * Hydrated field instances or untouched pending field payloads, keyed by field name.
	 *
	 * @var array<string, FieldInterface|array<string, mixed>>
	 */
	protected array $fields = [];

	/**
	 * @param array<array-key, mixed> $items
	 */
	public function __construct(
		protected readonly Collection $parent,
		array $items = [],
	) {
		foreach ($items as $name => $entry) {
			if (! is_array($entry)) {
				throw new InvalidDefinitionDataException(sprintf('Stored field "%s.%s" must be an array.', $this->parent->getName(), $name));
			}
			$this->fields[(string) $name] = $entry;
		}
	}

	/**
	 * Export all fields as plain-data arrays, preserving untouched pending payloads without hydrating them.
	 *
	 * @internal
	 *
	 * @return array<string, mixed>
	 */
	public function export(): array
	{
		$exported = [];

		foreach ($this->fields as $name => $entry) {
			$exported[$name] = $entry instanceof DefinitionNode ? $entry->exportDefinition() : $entry;
		}

		return $exported;
	}

	/**
	 * Export all fields as read-only runtime plain-data arrays for {@see Registry} hydration.
	 *
	 * @internal
	 *
	 * @return array<string, mixed>
	 */
	public function exportRuntime(): array
	{
		$exported = [];

		foreach (array_keys($this->fields) as $name) {
			$field = $this->get((string) $name);
			if ($field instanceof DefinitionNode) {
				$exported[$name] = $field->exportRuntimeDefinition();
			}
		}

		return $exported;
	}

	public function count(): int
	{
		return count($this->fields);
	}

	/**
	 * @return list<string>
	 */
	public function getColumnNames(): array
	{
		return array_values(array_map(static function (FieldInterface $field) {
			return $field->getColumn();
		}, iterator_to_array($this)));
	}

	/**
	 * @return array<string, string>
	 */
	public function getFieldNameColumnNameMap(): array
	{
		$data = [];
		foreach ($this as $field) {
			$data[$field->getName()] = $field->getColumn();
		}

		return $data;
	}

	/**
	 * @return list<string>
	 */
	public function getNames(): array
	{
		return array_keys($this->fields);
	}

	public function has(string $name): bool
	{
		return array_key_exists($name, $this->fields);
	}

	public function hasColumn(string $name): bool
	{
		foreach ($this as $field) {
			if ($field->getColumn() === $name) {
				return true;
			}
		}

		return false;
	}

	public function get(string $name): FieldInterface
	{
		if (! array_key_exists($name, $this->fields)) {
			throw new FieldException("Undefined field `{$name}`.");
		}

		$entry = $this->fields[$name];
		if (! is_array($entry)) {
			if ($entry instanceof DefinitionNode) {
				/** @var FieldInterface $entry */
				return $entry;
			}

			throw new FieldException("Undefined field `{$name}`.");
		}

		$field = $this->restoreField($name, $entry);
		$this->fields[$name] = $field;

		return $field;
	}

	public function getKeyByColumnName(string $name): string
	{
		foreach ($this as $key => $field) {
			if ($field->getColumn() === $name) {
				return $key;
			}
		}

		throw new FieldException("Undefined field with column name `{$name}`.");
	}

	public function getByColumnName(string $name): FieldInterface
	{
		foreach ($this as $field) {
			if ($field->getColumn() === $name) {
				return $field;
			}
		}

		throw new FieldException("Undefined field with column name `{$name}`.");
	}

	public function getIterator(): Traversable
	{
		$fields = [];
		foreach (array_keys($this->fields) as $name) {
			$fields[$name] = $this->get((string) $name);
		}

		return new ArrayIterator($fields);
	}

	/**
	 * @param array<string, mixed> $entry
	 */
	protected function restoreField(string $name, array $entry): FieldInterface
	{
		return DefinitionFactory::restoreRuntime($this->parent, $name, $entry, FieldInterface::class, 'field');
	}
}
