<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\ConditionalRowCommand;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;

/**
 * Shared target-collection and inverse-FK ownership checks for persistence planners.
 *
 * @internal
 */
final class InverseOwnershipGuard
{
	public static function assertTargetCollection(RelationInterface $relation, RecordState $target): void
	{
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

	/** @param array<string, mixed>|null $childValues */
	public static function conflictsWithOwner(
		RelationInterface $relation,
		RecordState $owner,
		RecordState $child,
		?array $childValues = null,
	): bool {
		try {
			$innerKeys = array_values(array_map('strval', $relation->getInnerKeys()));
			$outerKeys = array_values(array_map('strval', $relation->getOuterKeys()));
		} catch (LogicException) {
			return false;
		}

		$childValues ??= $child->getValues();
		foreach ($innerKeys as $index => $innerField) {
			$outerField = $outerKeys[$index] ?? '';
			if ($outerField === '' || ! array_key_exists($outerField, $childValues)) {
				continue;
			}

			$childValue = self::unwrapValue($childValues[$outerField]);
			if ($childValue instanceof ValueRef) {
				if ($childValue->getRecord() !== $owner || $childValue->getField() !== $innerField) {
					return true;
				}

				continue;
			}

			if ($childValue === null) {
				return true;
			}

			[$hasOwnerValue, $ownerValue] = self::ownerFieldValue($owner, $innerField);
			if (! $hasOwnerValue) {
				continue;
			}

			if ($ownerValue === null || $ownerValue instanceof ValueRef) {
				return true;
			}

			if ($childValue !== $ownerValue) {
				return true;
			}
		}

		return false;
	}

	public static function assertPersistedOwnerForUnlink(
		RelationInterface $relation,
		RecordState $owner,
		RecordState $child,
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

	public static function requireOwnerOrder(
		PersistenceContext $context,
		RelationInterface $relation,
		RecordState $owner,
		RecordState $child,
	): void {
		if ($child->getKey() === null) {
			return;
		}

		$ownerKey = $owner->getKey();
		if ($ownerKey === null) {
			return;
		}

		$pairing = $relation->getKeyPairing();
		if (array_diff($pairing->getLeftFields(), array_keys($ownerKey->getValues())) !== []) {
			$context->requireRecordOrder($child, $owner);
		}
	}

	public static function guardCommand(
		ConditionalRowCommand $command,
		RelationInterface $relation,
		RecordState $owner,
	): void {
		$ownerKey = $owner->getKey();
		if ($ownerKey === null) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' cannot verify ownership without a persisted owner identity.",
				$relation->getName(),
			));
		}

		$pairing = $relation->getKeyPairing();
		$ownerIdentity = $ownerKey->getValues();
		if (array_diff($pairing->getLeftFields(), array_keys($ownerIdentity)) === []) {
			foreach ($pairing->getPairs() as $pair) {
				$command->where($command->field($pair['right'])->eq($ownerIdentity[$pair['left']]));
			}

			return;
		}

		$ownerCollection = $owner->getCollection();
		$targetCollection = $command->getCollection();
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
			$exists->where($command->field($pair['right'])->eq($exists->field($pair['left'])));
		}

		$command->where(x()->exists($exists));
	}

	private static function physicalTableName(CollectionInterface $collection): string
	{
		$table = $collection->getTable();

		return $table !== '' ? $table : $collection->getName();
	}

	/**
	 * @return array{0: bool, 1: mixed}
	 */
	private static function ownerFieldValue(RecordState $owner, string $field): array
	{
		if ($owner->isNew()) {
			if ($owner->hasValue($field)) {
				return [true, self::unwrapValue($owner->getValue($field))];
			}

			$keyValues = $owner->getKey()?->getValues() ?? [];
			if (array_key_exists($field, $keyValues)) {
				return [true, self::unwrapValue($keyValues[$field])];
			}

			return [false, null];
		}

		$originalValues = $owner->getOriginalValues();
		if (array_key_exists($field, $originalValues)) {
			return [true, self::unwrapValue($originalValues[$field])];
		}

		$keyValues = $owner->getKey()?->getValues() ?? [];
		if (array_key_exists($field, $keyValues)) {
			return [true, self::unwrapValue($keyValues[$field])];
		}

		if ($owner->hasValue($field) && ! array_key_exists($field, $owner->getDirtyValues())) {
			return [true, self::unwrapValue($owner->getValue($field))];
		}

		return [false, null];
	}

	private static function unwrapValue(mixed $value): mixed
	{
		if ($value instanceof ValueRef && $value->isResolved()) {
			return $value->resolve();
		}

		return $value;
	}
}
