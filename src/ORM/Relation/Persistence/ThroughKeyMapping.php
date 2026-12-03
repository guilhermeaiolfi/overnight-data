<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;

/** @internal Binds the two endpoint mappings to the values of one through row. */
final class ThroughKeyMapping
{
	private readonly RelationKeyPairing $ownerKeys;
	private readonly RelationKeyPairing $targetKeys;

	public function __construct(private readonly M2MRelation $relation)
	{
		$this->ownerKeys = $relation->getKeyPairing();
		$this->targetKeys = $relation->getThrough()->getKeyPairing()->reverse();
	}

	/** @return array<string, mixed> */
	public function references(RecordState $owner, RecordState $target): array
	{
		return $this->merge($this->referencesFrom($owner, $this->ownerKeys), $this->referencesFrom($target, $this->targetKeys));
	}

	/**
	 * Use persisted endpoint values where available. If only one endpoint has
	 * a baseline for a shared field, match the values being written on both.
	 *
	 * @return array{values: array<string, mixed>, before: list<RecordState>, after: list<RecordState>}
	 */
	public function removal(RecordState $owner, RecordState $target): array
	{
		$values = $before = $after = [];
		foreach ([[$owner, $this->ownerKeys], [$target, $this->targetKeys]] as [$record, $pairing]) {
			$baseline = $this->baselineFrom($record, $pairing);
			if ($baseline === null) {
				$after[] = $record;
				$values[] = $this->referencesFrom($record, $pairing);
			} else {
				$before[] = $record;
				$values[] = $baseline;
			}
		}

		if ($before !== [] && $after !== [] && array_intersect_key(...$values) !== []) {
			return ['values' => $this->references($owner, $target), 'before' => [], 'after' => [$owner, $target]];
		}

		return ['values' => $this->merge(...$values), 'before' => $before, 'after' => $after];
	}

	/** @return array<string, ValueRef> */
	private function referencesFrom(RecordState $record, RelationKeyPairing $pairing): array
	{
		$values = [];
		foreach ($pairing->getPairs() as ['left' => $source, 'right' => $field]) {
			$values[$field] = $record->getValueRef($source);
		}

		return $values;
	}

	/** @return array<string, mixed>|null */
	private function baselineFrom(RecordState $record, RelationKeyPairing $pairing): ?array
	{
		$original = $record->getOriginalValues();
		$values = [];
		foreach ($pairing->getPairs() as ['left' => $source, 'right' => $field]) {
			$value = $original[$source] ?? null;
			if ($value === null || $value instanceof ValueRef) {
				return null;
			}
			$values[$field] = $value;
		}

		return $values;
	}

	/**
	 * @param array<string, mixed> $ownerValues
	 * @param array<string, mixed> $targetValues
	 * @return array<string, mixed>
	 */
	private function merge(array $ownerValues, array $targetValues): array
	{
		foreach (array_intersect_key($targetValues, $ownerValues) as $field => $targetValue) {
			$ownerValue = $ownerValues[$field];
			if ($ownerValue instanceof ValueRef && $targetValue instanceof ValueRef) {
				$targetValues[$field] = $ownerValue->matching($targetValue);
			} elseif (! ValueRef::valuesMatch($ownerValue, $targetValue)) {
				throw new RelationPersistenceException(sprintf(
					"Relation '%s' requires matching endpoint values for shared through field '%s'.",
					$this->relation->getName(),
					$field,
				));
			}
		}

		return array_replace($ownerValues, $targetValues);
	}
}
