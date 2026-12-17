<?php

declare(strict_types=1);

namespace ON\Data\ORM\Record;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\RuntimeDefinition;
use ON\Data\Key;
use ON\Data\ORM\Exception\StateException;

final readonly class RecordSnapshot
{
	private string $stateHash;

	/**
	 * @param array<string, mixed> $originalValues
	 * @param array<string, mixed> $values
	 */
	public function __construct(
		private CollectionInterface $collection,
		private ?Key $key,
		?string $stateHash,
		private RecordLifecycle $lifecycle,
		private array $originalValues,
		private array $values,
	) {
		RuntimeDefinition::assertBuilt($collection, 'RecordSnapshot');
		$this->stateHash = $stateHash ?? sprintf('%s#s%d', $collection->getName(), spl_object_id($this));
	}

	public static function fromState(RecordState $state): self
	{
		return new self(
			$state->getCollection(),
			$state->getKey(),
			$state->getStateHash(),
			$state->getLifecycle(),
			$state->getOriginalValues(),
			$state->getValues(),
		);
	}

	/**
	 * @param array<string, mixed> $updates
	 */
	public static function fromStateWithUpdates(RecordState $state, array $updates): self
	{
		$values = $state->getValues();
		$changed = false;
		foreach ($updates as $field => $value) {
			if (! array_key_exists($field, $values) || $values[$field] !== $value) {
				$values[$field] = $value;
				$changed = true;
			}
		}

		$lifecycle = $state->getLifecycle();
		if ($changed && $lifecycle === RecordLifecycle::CLEAN) {
			$lifecycle = RecordLifecycle::DIRTY;
		}

		return new self(
			$state->getCollection(),
			$state->getKey(),
			$state->getStateHash(),
			$lifecycle,
			$state->getOriginalValues(),
			$values,
		);
	}

	/**
	 * @param array<string, mixed> $values
	 */
	public static function new(CollectionInterface $collection, array $values = [], ?string $stateHash = null): self
	{
		return new self(
			$collection,
			null,
			$stateHash,
			RecordLifecycle::NEW,
			$values,
			$values,
		);
	}

	/**
	 * @param array<string, mixed> $values
	 */
	public static function clean(Key $key, array $values): self
	{
		return new self(
			$key->getCollection(),
			$key,
			$key->getHash(),
			RecordLifecycle::CLEAN,
			$values,
			$values,
		);
	}

	public function getCollection(): CollectionInterface
	{
		return $this->collection;
	}

	public function getKey(): ?Key
	{
		return $this->key;
	}

	public function hasKey(): bool
	{
		return $this->key instanceof Key;
	}

	public function getStateHash(): string
	{
		return $this->stateHash;
	}

	public function getLifecycle(): RecordLifecycle
	{
		return $this->lifecycle;
	}

	public function isNew(): bool
	{
		return $this->lifecycle === RecordLifecycle::NEW;
	}

	public function isClean(): bool
	{
		return $this->lifecycle === RecordLifecycle::CLEAN;
	}

	public function isDirty(): bool
	{
		return $this->lifecycle === RecordLifecycle::DIRTY;
	}

	public function isRemoved(): bool
	{
		return $this->lifecycle === RecordLifecycle::REMOVED;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getOriginalValues(): array
	{
		return $this->originalValues;
	}

	public function hasOriginalValue(string $field): bool
	{
		return array_key_exists($field, $this->originalValues);
	}

	public function getOriginalValue(string $field): mixed
	{
		if (! array_key_exists($field, $this->originalValues)) {
			throw new StateException(sprintf(
				"Record snapshot for collection '%s' does not contain original field '%s'. Load the full record instead of referencing it only by identity.",
				$this->collection->getName(),
				$field,
			));
		}

		return $this->originalValues[$field];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getValues(): array
	{
		return $this->values;
	}

	public function hasValue(string $field): bool
	{
		return array_key_exists($field, $this->values);
	}

	public function getValue(string $field): mixed
	{
		if (! array_key_exists($field, $this->values)) {
			throw new StateException(sprintf(
				"Record state for collection '%s' does not contain field '%s'.",
				$this->collection->getName(),
				$field,
			));
		}

		return $this->values[$field];
	}

	/**
	 * @return list<string>
	 */
	public function getDirtyFields(): array
	{
		if ($this->isNew()) {
			return array_keys($this->values);
		}

		$fields = [];
		foreach ($this->values as $field => $value) {
			if (! array_key_exists($field, $this->originalValues) || $this->originalValues[$field] !== $value) {
				$fields[] = $field;
			}
		}

		foreach (array_keys($this->originalValues) as $field) {
			if (! array_key_exists($field, $this->values)) {
				$fields[] = $field;
			}
		}

		return $fields;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getDirtyValues(): array
	{
		$dirty = [];
		foreach ($this->getDirtyFields() as $field) {
			if (array_key_exists($field, $this->values)) {
				$dirty[$field] = $this->values[$field];
			}
		}

		return $dirty;
	}

	public function getValueRef(string $field): ValueRef
	{
		return ValueRef::field($this, $field);
	}
}
