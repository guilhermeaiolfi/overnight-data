<?php

declare(strict_types=1);

namespace ON\Data\ORM\Support;

use function array_key_exists;
use InvalidArgumentException;
use function is_array;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Write\Origin;
use ON\Data\Record\ValueRef;
use ON\Data\Support\ImmutableValue;

/**
 * Field collection shared by ChangeSet and Command.
 * Mutable during construction/enrichment; immutable after freeze().
 *
 * - set() overwrites while mutable (getOrigin() tracks the latest assignment).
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
	 * Accepts set('field', $value, $origin) or set(['a' => 1, 'b' => 2], origin: Origin::Behavior).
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
		return array_key_exists($field, $this->values);
	}

	public function get(string $field): mixed
	{
		if (! $this->has($field)) {
			throw new InvalidArgumentException("Field '{$field}' is not present.");
		}

		return $this->values[$field];
	}

	public function getOrigin(string $field): ?Origin
	{
		return $this->origins[$field] ?? null;
	}

	/** @return array<string, mixed> */
	public function getAll(): array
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
		$this->values[$field] = $value instanceof ValueRef ? $value : ImmutableValue::isolate($value);
		$this->origins[$field] = $origin;
	}

	private function assertMutable(): void
	{
		if ($this->frozen) {
			throw new LogicException('Cannot modify frozen FieldValues.');
		}
	}
}
