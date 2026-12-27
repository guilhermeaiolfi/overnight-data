<?php

declare(strict_types=1);

namespace ON\Data\ORM\Support;

use function array_key_exists;
use InvalidArgumentException;
use function is_array;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Collection\FieldAliases;
use ON\Data\ORM\Write\Origin;

/**
 * Coleção de campos compartilhada por ChangeSet e Command.
 * Mutável durante construção/enriquecimento; imutável após freeze().
 *
 * - set() sobrescreve normalmente enquanto mutável (originOf acompanha a última atribuição).
 */
final class FieldValues
{
	/** @var array<string, mixed> */
	private array $values = [];

	/** @var array<string, Origin> */
	private array $origins = [];

	private bool $frozen = false;

	public function __construct(
		private readonly Origin $defaultOrigin = Origin::Behavior,
		private readonly ?CollectionInterface $collection = null,
	) {
	}

	/**
	 * Aceita set('campo', $valor, $origin) ou set(['a' => 1, 'b' => 2], origin: Origin::Behavior).
	 *
	 * @param string|array<string, mixed> $fieldOrMap
	 */
	public function set(string|array $fieldOrMap, mixed $value = null, ?Origin $origin = null): self
	{
		$this->assertMutable();
		$resolvedOrigin = $origin ?? $this->defaultOrigin;

		if (is_array($fieldOrMap)) {
			foreach ($fieldOrMap as $field => $itemValue) {
				$this->assign((string) $field, $itemValue, $resolvedOrigin);
			}

			return $this;
		}

		$this->assign($fieldOrMap, $value, $resolvedOrigin);

		return $this;
	}

	public function has(string $field): bool
	{
		return array_key_exists($this->assignedName($field), $this->values);
	}

	/** @internal Preserve an existing assignment's logical name when merging a shared value. */
	public function assignedName(string $field): string
	{
		if (array_key_exists($field, $this->values)) {
			return $field;
		}
		foreach ($this->collection?->fieldAliases()->group($field) ?? [] as $alias) {
			if (array_key_exists($alias, $this->values)) {
				return $alias;
			}
		}

		return $field;
	}

	public function get(string $field): mixed
	{
		if (! $this->has($field)) {
			throw new InvalidArgumentException("Field '{$field}' is not present.");
		}

		return $this->values[$this->assignedName($field)];
	}

	public function originOf(string $field): ?Origin
	{
		return $this->origins[$this->assignedName($field)] ?? null;
	}

	/** @return array<string, mixed> */
	public function all(): array
	{
		return $this->values;
	}

	public function isEmpty(): bool
	{
		return $this->values === [];
	}

	public function isFrozen(): bool
	{
		return $this->frozen;
	}

	public function freeze(): void
	{
		$this->frozen = true;
	}

	private function assign(string $field, mixed $value, Origin $origin): void
	{
		if ($field === '') {
			throw new InvalidArgumentException('Field name cannot be empty.');
		}

		if ($this->collection !== null && ! $this->collection->hasField($field)) {
			throw new InvalidArgumentException("Unknown field '{$this->collection->getName()}.{$field}'.");
		}
		$assigned = $this->assignedName($field);
		if ($assigned !== $field && ! FieldAliases::valuesEqual($this->values[$assigned], $value)) {
			throw new InvalidArgumentException("Conflicting aliases '{$assigned}' and '{$field}'.");
		}
		$this->values[$field] = $value;
		$this->origins[$field] = $origin;
	}

	private function assertMutable(): void
	{
		if ($this->frozen) {
			throw new LogicException('Cannot modify frozen FieldValues.');
		}
	}
}
