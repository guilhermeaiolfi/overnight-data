<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use ON\Data\Definition\Collection\AbstractCollection;
use ON\Data\Definition\Exception\DefinitionNameConflictException;
use ON\Data\Definition\Exception\FieldException;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Exception\SealedDefinitionException;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Support\DefinitionNode;
use Traversable;

/**
 * @implements IteratorAggregate<string, FieldInterface>
 */
final class FieldMap implements IteratorAggregate, Countable
{
	/**
	 * Hydrated field instances or untouched pending field payloads, keyed by field name.
	 *
	 * @var array<string, FieldInterface|array<string, mixed>>
	 */
	private array $fields = [];

	public function __construct(
		private AbstractCollection $parent,
	) {
	}

	/**
	 * Create a map seeded with pending raw field payloads for lazy restoration.
	 *
	 * @internal
	 *
	 * @param array<array-key, mixed> $items
	 */
	public static function fromPending(AbstractCollection $parent, array $items): self
	{
		$map = new self($parent);
		foreach ($items as $name => $entry) {
			if (! is_array($entry)) {
				throw new InvalidDefinitionDataException(sprintf('Stored field "%s.%s" must be an array.', $parent->getName(), $name));
			}
			$map->fields[(string) $name] = $entry;
		}

		return $map;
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

		$field = DefinitionFactory::restore($this->parent, $name, $entry, FieldInterface::class, 'field');
		$this->fields[$name] = $field;

		return $field;
	}

	public function createOrReturn(string $name, string $class, ?string $type = null): FieldInterface
	{
		if ($this->parent->isSealed()) {
			throw new SealedDefinitionException(sprintf(
				"Cannot mutate sealed runtime collection '%s' field map via createOrReturn(). Edit Definitions and call build() instead.",
				$this->parent->getName(),
			));
		}

		if ($this->parent->hasRelation($name)) {
			throw new DefinitionNameConflictException(
				sprintf(
					"Definition '%s' member name '%s' is already used by a relation. Field and relation member names must be unique within a collection.",
					$this->parent->getName(),
					$name
				)
			);
		}

		if ($this->has($name)) {
			$field = $this->get($name);
			if ($field::class !== $class) {
				throw new InvalidDefinitionClassException(
					sprintf("Cannot redefine field '%s' with class '%s'; stored class is '%s'.", $name, $class, $field::class)
				);
			}

			return $field;
		}

		$field = DefinitionFactory::create($this->parent, $name, $class, FieldInterface::class, 'field');
		if ($type !== null && method_exists($field, 'type')) {
			$field->type($type);
		}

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
}
