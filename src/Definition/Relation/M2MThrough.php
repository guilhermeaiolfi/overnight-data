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

	public function collection(string $collectionName): self
	{
		$this->collectionName = $collectionName;

		return $this;
	}

	public function getCollectionName(): string
	{
		return $this->collectionName;
	}

	public function getCollection(): CollectionInterface
	{
		$collection = $this->relation()->getParent()->getRegistry()->getCollection($this->collectionName);
		if ($collection === null) {
			throw new LogicException("Target collection {$this->collectionName} is not registered.");
		}

		return $collection;
	}

	public function innerKey(string|array $fieldName): self
	{
		$normalized = RelationKeyPairing::normalizeFields($fieldName, 'throughInnerKey');
		$this->validateKeyCounts($normalized, $this->outerKeys);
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

	public function outerKey(string|array $fieldName): self
	{
		$normalized = RelationKeyPairing::normalizeFields($fieldName, 'throughOuterKey');
		$this->validateKeyCounts($this->innerKeys, $normalized);
		$this->outerKeys = $normalized;
		$this->resetKeyPairing();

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

	public function getInnerKeys(): array
	{
		if ($this->innerKeys === []) {
			throw new LogicException('Inner key is not defined for many-to-many through relation.');
		}

		return $this->innerKeys;
	}

	public function getOuterKeys(): array
	{
		if ($this->outerKeys === []) {
			throw new LogicException('Outer key is not defined for many-to-many through relation.');
		}

		return $this->outerKeys;
	}

	public function where(array $where): self
	{
		$this->where = PlainData::sanitizeArray($where, 'through.where');

		return $this;
	}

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
		$this->keyPairing = null;
	}

	private function relation(): M2MRelation
	{
		$owner = $this->owner();

		return $owner instanceof M2MRelation
			? $owner
			: throw new LogicException('Many-to-many through owner is invalid.');
	}

	/**
	 * @param list<string> $innerKeys
	 * @param list<string> $outerKeys
	 */
	private function validateKeyCounts(array $innerKeys, array $outerKeys): void
	{
		if ($innerKeys !== [] && $outerKeys !== [] && count($innerKeys) !== count($outerKeys)) {
			throw new InvalidArgumentException(
				sprintf(
					'Many-to-many through key count mismatch: throughInnerKeys has %d entries and throughOuterKeys has %d.',
					count($innerKeys),
					count($outerKeys)
				)
			);
		}

		try {
			$relationInnerKeys = $this->relation()->getInnerKeys();
			if ($innerKeys !== [] && count($innerKeys) !== count($relationInnerKeys)) {
				throw new InvalidArgumentException(
					sprintf(
						'Many-to-many through inner key count mismatch: relation getInnerKeys() has %d entries and through getInnerKeys() has %d.',
						count($relationInnerKeys),
						count($innerKeys)
					)
				);
			}
		} catch (LogicException) {
		}

		try {
			$relationOuterKeys = $this->relation()->getOuterKeys();
			if ($outerKeys !== [] && count($outerKeys) !== count($relationOuterKeys)) {
				throw new InvalidArgumentException(
					sprintf(
						'Many-to-many through outer key count mismatch: relation getOuterKeys() has %d entries and through getOuterKeys() has %d.',
						count($relationOuterKeys),
						count($outerKeys)
					)
				);
			}
		} catch (LogicException) {
		}
	}
}
