<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Support\DefinitionNode;

/**
 * Junction-table configuration for a {@see M2MRelation}.
 */
class M2MThrough extends DefinitionNode implements RelationSchemaResolverInterface
{
	use ResolvesRelationSchema;

	private ?RelationKeyPairing $keyPairing = null;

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
		$collection = $this->collectionLookup()->getCollection($name);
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

	public function getKeyPairing(): RelationKeyPairing
	{
		if (! $this->isBuilt()) {
			return RelationKeyPairing::from($this->getOuterKeys(), $this->relation()->getOuterKeys());
		}

		return $this->keyPairing ??= RelationKeyPairing::from(
			$this->getOuterKeys(),
			$this->relation()->getOuterKeys(),
		);
	}

	protected function createSchema(array $sourceValues): RelationSchema
	{
		return new RelationSchema(
			$this->getCollection(),
			$this->relation()->getCollection(),
			$this->getKeyPairing(),
			RelationCardinality::SINGLE,
			ReferenceSide::SOURCE,
		);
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
