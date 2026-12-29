<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionNode;
use ON\Data\Definition\Field\FieldInterface;

/**
 * Junction-table configuration for a {@see M2MRelation}.
 */
class M2MThrough extends DefinitionNode
{
	private ?BelongsToRelation $targetRelation = null;

	/** Opt one logical membership field into explicit selections. */
	public function expose(string $field, bool $writable = false): static
	{
		$fields = $this->getExposedFields();
		$fields[$field] = $writable;

		return $this->set('exposed_fields', $fields);
	}

	/** @return array<string, bool> */
	public function getExposedFields(): array
	{
		return $this->getArray('exposed_fields');
	}

	public function collection(string $collectionName): static
	{
		return $this->set('collectionName', $collectionName);
	}

	public function getCollectionName(): string
	{
		return $this->getString('collectionName');
	}

	public function getCollection(): CollectionInterface
	{
		$name = $this->getCollectionName();
		$collection = $this->collectionLookup()->resolveCollection($name);
		if ($collection === null) {
			throw new LogicException("Target collection {$name} is not registered.");
		}

		return $collection;
	}

	/**
	 * @param string|list<string> $fieldName
	 */
	public function innerKey(string|array $fieldName): static
	{
		$this->assertMutable();
		$normalized = RelationKeyPairing::normalizeFields($fieldName, 'throughInnerKey');
		if (count($normalized) !== count(array_unique($normalized))) {
			throw new InvalidArgumentException('Many-to-many through contains duplicate inner keys.');
		}

		return $this->set('inner_keys', $normalized);
	}

	/**
	 * @return string|list<string>
	 */
	public function getInnerKey(): string|array
	{
		$keys = $this->getInnerKeys();
		if (count($keys) !== 1) {
			throw new LogicException('getInnerKey() is only available for single-key through relations. Use getInnerKeys() instead.');
		}

		return $keys[0];
	}

	public function getInnerField(): FieldInterface
	{
		$keys = $this->getInnerKeys();
		if (count($keys) !== 1) {
			throw new LogicException('getInnerField() is only available for single-key through relations. Use getInnerKeys() instead.');
		}

		return $this->getCollection()->getFields()->get($keys[0]);
	}

	/**
	 * @param string|list<string> $fieldName
	 */
	public function outerKey(string|array $fieldName): static
	{
		$this->assertMutable();
		$normalized = RelationKeyPairing::normalizeFields($fieldName, 'throughOuterKey');
		if (count($normalized) !== count(array_unique($normalized))) {
			throw new InvalidArgumentException('Many-to-many through contains duplicate outer keys.');
		}

		return $this->set('outer_keys', $normalized);
	}

	/**
	 * @return string|list<string>
	 */
	public function getOuterKey(): string|array
	{
		$keys = $this->getOuterKeys();
		if (count($keys) !== 1) {
			throw new LogicException('getOuterKey() is only available for single-key through relations. Use getOuterKeys() instead.');
		}

		return $keys[0];
	}

	public function getOuterField(): FieldInterface
	{
		$keys = $this->getOuterKeys();
		if (count($keys) !== 1) {
			throw new LogicException('getOuterField() is only available for single-key through relations. Use getOuterKeys() instead.');
		}

		return $this->getCollection()->getFields()->get($keys[0]);
	}

	/**
	 * @return list<string>
	 */
	public function getInnerKeys(): array
	{
		/** @var list<string> $keys */
		$keys = $this->getArray('inner_keys');
		if ($keys === []) {
			throw new LogicException('Inner key is not defined for many-to-many through relation.');
		}

		return $keys;
	}

	/**
	 * @return list<string>
	 */
	public function getOuterKeys(): array
	{
		/** @var list<string> $keys */
		$keys = $this->getArray('outer_keys');
		if ($keys === []) {
			throw new LogicException('Outer key is not defined for many-to-many through relation.');
		}

		return $keys;
	}

	/**
	 * @internal
	 *
	 * @return list<string>
	 */
	public function rawInnerKeys(): array
	{
		/** @var list<string> $keys */
		$keys = $this->getArray('inner_keys');

		return $keys;
	}

	/**
	 * @internal
	 *
	 * @return list<string>
	 */
	public function rawOuterKeys(): array
	{
		/** @var list<string> $keys */
		$keys = $this->getArray('outer_keys');

		return $keys;
	}

	/**
	 * @param array<array-key, mixed> $where
	 */
	public function where(array $where): static
	{
		return $this->set('where', $where);
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getWhere(): array
	{
		return $this->getArray('where');
	}

	/** @internal */
	public function bindTargetRelation(BelongsToRelation $relation): void
	{
		$this->set('target_relation', $relation->getName());
	}

	public function getTargetRelation(): BelongsToRelation
	{
		if ($this->targetRelation !== null) {
			return $this->targetRelation;
		}
		$pivot = $this->getCollection();
		$name = $this->getString('target_relation');
		$relation = $this->relation();
		if ($name === '') {
			if (! $pivot instanceof Collection || $pivot->isGenerated()) {
				throw new LogicException('Missing pivot target relation.');
			}
			$link = PivotEndpoint::forExplicitCollection($pivot, $this);
		} else {
			$link = $pivot->getRelation($name);
			if (! $link instanceof BelongsToRelation || $link->getCollectionName() !== $relation->getCollectionName()
				|| $link->getInnerKeys() !== $this->getOuterKeys() || $link->getOuterKeys() !== $relation->getOuterKeys()
				|| $link->getWhere() !== []) {
				throw new LogicException("Invalid pivot target relation '{$name}'.");
			}
		}
		if ($this->isBuilt()) {
			$this->targetRelation = $link;
		}

		return $link;
	}

	public function getKeyPairing(): RelationKeyPairing
	{
		return $this->isBuilt() ? $this->getTargetRelation()->getKeyPairing()
			: RelationKeyPairing::from($this->getOuterKeys(), $this->relation()->getOuterKeys());
	}

	public function resolveSchema(): RelationSchema
	{
		return $this->getTargetRelation()->resolveSchema();
	}

	public function end(): M2MRelation
	{
		return $this->relation();
	}

	private function relation(): M2MRelation
	{
		$owner = $this->owner();

		return $owner instanceof M2MRelation
			? $owner
			: throw new LogicException('Many-to-many through owner is invalid.');
	}
}
