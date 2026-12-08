<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\RecordState;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;

/**
 * Shared target-collection and inverse-FK ownership checks for persistence planners.
 *
 * @internal
 */
final class InverseOwnershipGuard
{
	public static function assertTargetCollection(
		RelationInterface $relation,
		RecordState|RecordSnapshot $target,
	): void {
		$expected = $relation->getCollection()->getName();
		$actual = $target->getCollection()->getName();
		if ($actual !== $expected) {
			throw new StateException(sprintf(
				"Relation '%s' expects targets from collection '%s', got '%s'.",
				$relation->getName(),
				$expected,
				$actual,
			));
		}
	}

	public static function conflictsWithOwner(
		RelationInterface $relation,
		RecordState|RecordSnapshot $owner,
		RecordState|RecordSnapshot $child,
	): bool {
		try {
			$innerKeys = array_values(array_map('strval', $relation->getInnerKeys()));
			$outerKeys = array_values(array_map('strval', $relation->getOuterKeys()));
		} catch (LogicException) {
			return false;
		}

		$childValues = $child->getValues();
		foreach ($innerKeys as $index => $innerField) {
			$outerField = $outerKeys[$index] ?? '';
			if ($outerField === '' || ! array_key_exists($outerField, $childValues)) {
				continue;
			}

			$childValue = $childValues[$outerField];
			if ($childValue === null) {
				return true;
			}

			[$hasOwnerValue, $ownerValue] = self::ownerFieldValue($owner, $innerField);
			if (! $hasOwnerValue) {
				continue;
			}

			if ($ownerValue === null || $childValue !== $ownerValue) {
				return true;
			}
		}

		return false;
	}

	public static function assertPersistedOwnerForUnlink(
		RelationInterface $relation,
		RecordSnapshot $owner,
		RecordSnapshot $child,
	): void {
		if ($child->getKey() === null) {
			return;
		}

		if ($owner->getKey() === null) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' cannot verify ownership without a persisted owner identity.",
				$relation->getName(),
			));
		}
	}

	public static function guardEffect(
		RowEffect $effect,
		RelationInterface $relation,
		RecordSnapshot $owner,
	): RowEffect {
		if ($effect->getTarget()->getRecord()?->getKey() === null) {
			return $effect;
		}

		$ownerKey = $owner->getKey();
		if ($ownerKey === null) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' cannot verify ownership without a persisted owner identity.",
				$relation->getName(),
			));
		}

		$pairing = $relation->getKeyPairing();
		$ownerIdentity = $ownerKey->getValues();
		$resolvedLeftValues = [];
		$usesNonPkLeftField = false;
		$canGuardDirectly = true;

		foreach ($pairing->getLeftFields() as $leftField) {
			if (array_key_exists($leftField, $ownerIdentity)) {
				$resolvedLeftValues[$leftField] = $ownerIdentity[$leftField];

				continue;
			}

			if (! $owner->isNew() && $owner->hasOriginalValue($leftField)) {
				$value = $owner->getOriginalValue($leftField);
				if ($value !== null) {
					$resolvedLeftValues[$leftField] = $value;
					$usesNonPkLeftField = true;

					continue;
				}
			}

			$canGuardDirectly = false;

			break;
		}

		if ($canGuardDirectly) {
			$conditions = [];
			foreach ($pairing->getPairs() as $pair) {
				$conditions[] = $effect->field($pair['right'])->eq($resolvedLeftValues[$pair['left']]);
			}

			$guarded = $effect->where(...$conditions);

			return ($owner->isRemoved() || $usesNonPkLeftField) ? $guarded->before($owner) : $guarded;
		}

		$ownerCollection = $owner->getCollection();
		$targetCollection = $effect->getCollection();
		$ownerRow = new SelectQuery($ownerCollection);
		$ownerSelections = [];
		foreach (array_values(array_unique($pairing->getLeftFields())) as $leftField) {
			$ownerSelections[] = $ownerRow->field($leftField);
		}
		$ownerRow->select(...$ownerSelections);
		foreach ($ownerIdentity as $field => $value) {
			$ownerRow->where($ownerRow->field((string) $field)->eq($value));
		}
		$ownerRow->limit(1);

		$ownerTable = self::physicalTableName($ownerCollection);
		$targetTable = self::physicalTableName($targetCollection);
		$alias = 'matched_owner';
		if (strcasecmp($alias, $ownerTable) === 0 || strcasecmp($alias, $targetTable) === 0) {
			$alias = 'matched_relation_owner';
		}

		// Derived subquery + LIMIT 1 avoids MySQL's same-table UPDATE/DELETE subquery restriction.
		$exists = new SelectQuery($ownerRow->as($alias));
		$exists->select(x()->literal(1));
		foreach ($pairing->getPairs() as $pair) {
			$exists->where($effect->field($pair['right'])->eq($exists->field($pair['left'])));
		}

		return $effect->where(x()->exists($exists))->before($owner);
	}

	private static function physicalTableName(CollectionInterface $collection): string
	{
		$table = $collection->getTable();

		return $table !== '' ? $table : $collection->getName();
	}

	/**
	 * @return array{0: bool, 1: mixed}
	 */
	private static function ownerFieldValue(RecordState|RecordSnapshot $owner, string $field): array
	{
		if ($owner->isNew()) {
			if ($owner->hasValue($field)) {
				return [true, $owner->getValue($field)];
			}

			$keyValues = $owner->getKey()?->getValues() ?? [];
			if (array_key_exists($field, $keyValues)) {
				return [true, $keyValues[$field]];
			}

			return [false, null];
		}

		$originalValues = $owner->getOriginalValues();
		if (array_key_exists($field, $originalValues)) {
			return [true, $originalValues[$field]];
		}

		$keyValues = $owner->getKey()?->getValues() ?? [];
		if (array_key_exists($field, $keyValues)) {
			return [true, $keyValues[$field]];
		}

		if ($owner->hasValue($field) && ! array_key_exists($field, $owner->getDirtyValues())) {
			return [true, $owner->getValue($field)];
		}

		return [false, null];
	}
}
