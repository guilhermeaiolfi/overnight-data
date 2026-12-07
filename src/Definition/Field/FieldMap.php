<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use ArrayIterator;
use Closure;
use Countable;
use IteratorAggregate;
use LogicException;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Exception\DefinitionNameConflictException;
use ON\Data\Definition\Exception\FieldException;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Internal\DefinitionFactory;
use Traversable;

/**
 * @implements IteratorAggregate<string, FieldInterface>
 */
final class FieldMap implements IteratorAggregate, Countable
{
	/** @var array<string, mixed> */
	private array $items;

	/** @var array<string, FieldInterface> */
	private array $fields = [];

	/** @var (Closure(): array<int|string, array<string, mixed>>)|null */
	private ?Closure $readFields = null;

	/**
	 * @param array<string, mixed> $items
	 */
	public function __construct(
		private DefinitionInterface $parent,
		array &$items,
	) {
		$this->items = &$items;
	}

	/**
	 * @internal
	 *
	 * @param Closure(): array<int|string, array<string, mixed>> $readFields
	 */
	public static function computed(DefinitionInterface $parent, Closure $readFields): self
	{
		$items = [];
		$map = new self($parent, $items);
		$map->readFields = $readFields;

		return $map;
	}

	public function count(): int
	{
		return count($this->getDefinitions());
	}

	public function getColumnNames(): array
	{
		return array_values(array_map(static function (FieldInterface $field) {
			return $field->getColumn();
		}, iterator_to_array($this)));
	}

	public function getFieldNameColumnNameMap(): array
	{
		$data = [];
		foreach ($this as $field) {
			$data[$field->getName()] = $field->getColumn();
		}

		return $data;
	}

	public function getNames(): array
	{
		return array_keys($this->getDefinitions());
	}

	public function has(string $name): bool
	{
		return array_key_exists($name, $this->getDefinitions());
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
		if ($this->readFields !== null) {
			if (! $this->has($name)) {
				throw new FieldException("Undefined field `{$name}`.");
			}

			return $this->getComputedField($name);
		}

		if (! is_array($this->items[$name] ?? null)) {
			throw new FieldException("Undefined field `{$name}`.");
		}

		if (! isset($this->fields[$name])) {
			$items = &$this->items[$name];
			$this->fields[$name] = DefinitionFactory::restore($this->parent, $name, $items, FieldInterface::class, 'field');
		}

		return $this->fields[$name];
	}

	public function createOrReturn(string $name, string $class, array $values = []): FieldInterface
	{
		if ($this->readFields !== null) {
			throw new LogicException(sprintf("Fields of computed collection '%s' are defined by its source mapping.", $this->parent->getName()));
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

		$this->items[$name] = [];
		$items = &$this->items[$name];
		$this->fields[$name] = DefinitionFactory::create($this->parent, $name, $items, $class, FieldInterface::class, 'field', $values);

		return $this->fields[$name];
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
		if ($this->readFields !== null) {
			foreach ($this->getNames() as $name) {
				$fields[$name] = $this->getComputedField((string) $name);
			}

			return new ArrayIterator($fields);
		}

		foreach (array_keys($this->items) as $name) {
			$fields[$name] = $this->get((string) $name);
		}

		return new ArrayIterator($fields);
	}

	private function getComputedField(string $name): FieldInterface
	{
		return $this->fields[$name] ??= ComputedField::fromSource(
			$this->parent,
			$name,
			fn (): array => $this->readComputedDefinition($name),
		);
	}

	/** @return array<string, mixed> */
	private function readComputedDefinition(string $name): array
	{
		$definition = $this->readFields === null ? null : ($this->readFields)()[$name] ?? null;

		return $definition ?? throw new FieldException("Undefined field `{$name}`.");
	}

	/**
	 * @internal
	 *
	 * @return array<int|string, mixed>
	 */
	public function getDefinitions(): array
	{
		return $this->readFields === null ? $this->items : ($this->readFields)();
	}
}
