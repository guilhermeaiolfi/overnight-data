<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\MutableDefinitionInterface;

/**
 * Mutable authoring many-to-many junction metadata. Builds into read-only {@see M2MThrough}.
 */
class MutableM2MThrough extends M2MThrough implements MutableDefinitionInterface
{
	public function collection(string $collectionName): static
	{
		$this->collectionName = $collectionName;

		return $this;
	}

	/**
	 * @param string|list<string> $fieldName
	 */
	public function innerKey(string|array $fieldName): static
	{
		$normalized = RelationKeyPairing::normalizeFields($fieldName, 'throughInnerKey');
		if (count($normalized) !== count(array_unique($normalized))) {
			throw new InvalidArgumentException('Many-to-many through contains duplicate inner keys.');
		}
		$this->innerKeys = $normalized;
		$this->mutableRelation()->resetKeyPairing();

		return $this;
	}

	/**
	 * @param string|list<string> $fieldName
	 */
	public function outerKey(string|array $fieldName): static
	{
		$normalized = RelationKeyPairing::normalizeFields($fieldName, 'throughOuterKey');
		if (count($normalized) !== count(array_unique($normalized))) {
			throw new InvalidArgumentException('Many-to-many through contains duplicate outer keys.');
		}
		$this->outerKeys = $normalized;
		$this->keyPairing = null;

		return $this;
	}

	/**
	 * @param array<array-key, mixed> $where
	 */
	public function where(array $where): static
	{
		$this->where = PlainData::sanitizeArray($where, 'through.where');

		return $this;
	}

	public function end(): MutableM2MRelation
	{
		return $this->mutableRelation();
	}

	public function resetKeyPairing(): void
	{
		$this->keyPairing = null;
	}

	public function getRuntimeClass(): string
	{
		return $this->defaultRuntimeClass();
	}

	/**
	 * @return class-string<M2MThrough>
	 */
	protected function defaultRuntimeClass(): string
	{
		return M2MThrough::class;
	}

	private function mutableRelation(): MutableM2MRelation
	{
		$owner = $this->owner();

		return $owner instanceof MutableM2MRelation
			? $owner
			: throw new LogicException('Many-to-many through owner is invalid.');
	}
}
