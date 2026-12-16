<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Support\DefinitionNode;

class M2MThrough extends DefinitionNode
{
	private string $collectionName = '';

	/** @var list<string> */
	private array $innerKeys = [];

	/** @var list<string> */
	private array $outerKeys = [];

	/** @var array<array-key, mixed> */
	private array $where = [];

	private ?RelationKeyPairing $keyPairing = null;

	protected function exportState(): array
	{
		return [
			'collectionName' => $this->collectionName,
			'inner_keys' => $this->innerKeys,
			'outer_keys' => $this->outerKeys,
			'where' => $this->where,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (isset($state['collectionName']) && is_string($state['collectionName'])) {
			$this->collectionName = $state['collectionName'];
		}
		if (isset($state['inner_keys']) && is_array($state['inner_keys'])) {
			$this->innerKeys = array_values(array_map(static fn (mixed $key): string => (string) $key, $state['inner_keys']));
		}
		if (isset($state['outer_keys']) && is_array($state['outer_keys'])) {
			$this->outerKeys = array_values(array_map(static fn (mixed $key): string => (string) $key, $state['outer_keys']));
		}
		if (isset($state['where']) && is_array($state['where'])) {
			$this->where = PlainData::sanitizeArray($state['where'], 'through.where');
		}
		$this->keyPairing = null;
	}

	public function collection(string $collectionName): static
	{
		$this->assertMutable('collection');
		$this->collectionName = $collectionName;

		return $this;
	}

	public function getCollectionName(): string
	{
		return $this->collectionName;
	}

	public function getCollection(): CollectionInterface
	{
		$collection = $this->getRegistry()->getCollection($this->collectionName);
		if ($collection === null) {
			throw new LogicException("Target collection {$this->collectionName} is not registered.");
		}

		return $collection;
	}

	/**
	 * @param string|list<string> $fieldName
	 */
	public function innerKey(string|array $fieldName): static
	{
		$this->assertMutable('innerKey');
		$normalized = RelationKeyPairing::normalizeFields($fieldName, 'throughInnerKey');
		if (count($normalized) !== count(array_unique($normalized))) {
			throw new InvalidArgumentException('Many-to-many through contains duplicate inner keys.');
		}
		$this->innerKeys = $normalized;
		$this->relation()->resetKeyPairing();

		return $this;
	}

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
		$this->assertMutable('outerKey');
		$normalized = RelationKeyPairing::normalizeFields($fieldName, 'throughOuterKey');
		if (count($normalized) !== count(array_unique($normalized))) {
			throw new InvalidArgumentException('Many-to-many through contains duplicate outer keys.');
		}
		$this->outerKeys = $normalized;
		$this->keyPairing = null;

		return $this;
	}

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
		if ($this->innerKeys === []) {
			throw new LogicException('Inner key is not defined for many-to-many through relation.');
		}

		return $this->innerKeys;
	}

	/**
	 * @return list<string>
	 */
	public function getOuterKeys(): array
	{
		if ($this->outerKeys === []) {
			throw new LogicException('Outer key is not defined for many-to-many through relation.');
		}

		return $this->outerKeys;
	}

	/**
	 * @param array<array-key, mixed> $where
	 */
	public function where(array $where): static
	{
		$this->assertMutable('where');
		$this->where = PlainData::sanitizeArray($where, 'through.where');

		return $this;
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getWhere(): array
	{
		return $this->where;
	}

	public function getKeyPairing(): RelationKeyPairing
	{
		return $this->keyPairing ??= RelationKeyPairing::from(
			$this->getOuterKeys(),
			$this->relation()->getOuterKeys(),
		);
	}

	public function end(): M2MRelation
	{
		return $this->relation();
	}

	public function resetKeyPairing(): void
	{
		$this->assertMutable('resetKeyPairing');
		$this->keyPairing = null;
	}

	private function relation(): M2MRelation
	{
		$owner = $this->owner();

		return $owner instanceof M2MRelation
			? $owner
			: throw new LogicException('Many-to-many through owner is invalid.');
	}
}
