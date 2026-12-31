<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use ArrayIterator;
use InvalidArgumentException;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\DefinitionNode;
use ON\Data\Definition\Exception\DefinitionNameConflictException;
use ON\Data\Definition\Exception\FieldException;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Exception\SealedDefinitionException;
use ON\Data\Definition\Internal\DefinitionFactory;
use Traversable;

final class FieldMap implements FieldMapInterface
{
	/** @var array<string, array<string, mixed>> */
	private array $raw = [];

	/** @var array<string, ?FieldInterface> */
	private array $fields = [];

	/**
	 * @param array<array-key, mixed> $rawFields
	 */
	public function __construct(
		private readonly DefinitionInterface $parent,
		array $rawFields = [],
	) {
		foreach ($rawFields as $name => $entry) {
			if (! is_string($name) || $name === '' || ! is_array($entry)) {
				throw new InvalidDefinitionDataException(sprintf(
					"Stored field '%s' on '%s' must be an array.",
					(string) $name,
					$parent->getName(),
				));
			}

			/** @var array<string, mixed> $entry */
			$this->raw[$name] = $entry;
			$this->fields[$name] = null;
		}
	}

	public function count(): int
	{
		return count($this->fields);
	}

	public function getColumnNames(?array $fields = null): array
	{
		return array_map(fn (string $name): string => $this->get($name)->getColumn(), $fields ?? $this->getNames());
	}

	/** @return list<string> */
	public function getDatabaseGeneratedNames(int $when): array
	{
		$names = [];
		foreach ($this as $name => $field) {
			if ($field->isDatabaseGenerated() && $field->isGeneratedWhen($when)) {
				$names[] = $name;
			}
		}

		return $names;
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

		$cached = $this->fields[$name];
		if ($cached !== null) {
			return $cached;
		}

		/** @var FieldInterface $field */
		$field = DefinitionFactory::restore(
			$this->ownerNode(),
			$name,
			$this->raw[$name],
			FieldInterface::class,
			'field',
		);
		$this->fields[$name] = $field;
		unset($this->raw[$name]);

		return $field;
	}

	/**
	 * @internal
	 */
	public function createOrReturn(string $name, ?string $explicitClass = null, string $defaultClass = Field::class): FieldInterface
	{
		if ($this->parent->isBuilt()) {
			throw new SealedDefinitionException(sprintf(
				"Cannot modify sealed definition '%s' (%s) after building.",
				$this->parent->getName(),
				$this->parent::class,
			));
		}

		if (trim($name) === '') {
			throw new InvalidArgumentException('Field name cannot be empty.');
		}

		if ($this->parent->hasRelation($name)) {
			throw new DefinitionNameConflictException(
				sprintf(
					"Definition '%s' member name '%s' is already used by a relation. Field and relation member names must be unique within a collection.",
					$this->parent->getName(),
					$name,
				)
			);
		}

		if (array_key_exists($name, $this->fields)) {
			$field = $this->get($name);
			if ($explicitClass !== null && $field::class !== $explicitClass) {
				throw new InvalidDefinitionClassException(
					sprintf("Cannot redefine field '%s' with class '%s'; stored class is '%s'.", $name, $explicitClass, $field::class)
				);
			}

			return $field;
		}

		$class = $explicitClass ?? $defaultClass;

		/** @var FieldInterface $field */
		$field = DefinitionFactory::create($this->ownerNode(), $name, $class, FieldInterface::class, 'field');
		$this->fields[$name] = $field;

		return $field;
	}

	public function getKeyByColumnName(string $name): string
	{
		foreach ($this as $key => $field) {
			if ($field->getColumn() === $name) {
				return (string) $key;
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

	/**
	 * @return Traversable<string, FieldInterface>
	 */
	public function getIterator(): Traversable
	{
		$fields = [];
		foreach (array_keys($this->fields) as $name) {
			$fields[$name] = $this->get((string) $name);
		}

		return new ArrayIterator($fields);
	}

	/**
	 * @internal
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function exportAll(): array
	{
		$exported = [];
		foreach ($this->fields as $name => $field) {
			if ($field === null) {
				$exported[$name] = $this->raw[$name];

				continue;
			}

			if (! $field instanceof DefinitionNode) {
				throw new InvalidDefinitionClassException(sprintf(
					"Field '%s' (%s) must extend %s.",
					$name,
					$field::class,
					DefinitionNode::class,
				));
			}

			$exported[$name] = $field->exportDefinition();
		}

		return $exported;
	}

	private function ownerNode(): DefinitionNode
	{
		if (! $this->parent instanceof DefinitionNode) {
			throw new InvalidDefinitionClassException(sprintf(
				"Parent '%s' (%s) must extend %s.",
				$this->parent->getName(),
				$this->parent::class,
				DefinitionNode::class,
			));
		}

		return $this->parent;
	}
}
