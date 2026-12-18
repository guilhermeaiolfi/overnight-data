<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\RecordState;

/**
 * Shared inverse-FK link, unlink, and ownership validation for HasOne / HasMany planners.
 *
 * @internal
 */
abstract class AbstractInverseForeignKeyPlanner implements RelationPersistencePlannerInterface, MemberWriteGuard
{
	public function guardMemberWrite(RowEffect $effect, RelationInterface $relation, RecordSnapshot $owner): RowEffect
	{
		return InverseOwnershipGuard::guardEffect($effect, $relation, $owner);
	}

	protected function assertNoOwnershipConflict(
		RelationInterface $relation,
		RecordState $owner,
		RecordState $target,
	): void {
		if (InverseOwnershipGuard::conflictsWithOwner($relation, $owner, $target)) {
			throw new StateException(sprintf(
				"Relation '%s' on owner collection '%s' cannot unlink target because it no longer belongs to this owner.",
				$relation->getName(),
				$owner->getCollection()->getName(),
			));
		}
	}

	protected function planLink(
		RelationInterface $relation,
		RecordSnapshot $owner,
		RecordSnapshot $target,
	): RowEffect {
		$foreignKeys = [];
		foreach ($relation->getKeyPairing()->getPairs() as ['left' => $ownerField, 'right' => $targetField]) {
			$foreignKeys[$targetField] = $owner->getValueRef($ownerField);
		}

		return RowEffect::update($target, $foreignKeys);
	}

	protected function planUnlink(
		RelationInterface $relation,
		RecordSnapshot $owner,
		RecordSnapshot $target,
	): RowEffect {
		if (InverseOwnershipGuard::conflictsWithOwner($relation, $owner, $target)) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' on owner collection '%s' cannot unlink target because it no longer belongs to this owner.",
				$relation->getName(),
				$owner->getCollection()->getName(),
			));
		}

		$exclusive = $relation->isExclusive();
		if (! $exclusive && ! $relation->isNullable()) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' on owner collection '%s' cannot unlink target by nulling outer keys because the relation is not nullable.",
				$relation->getName(),
				$owner->getCollection()->getName(),
			));
		}

		InverseOwnershipGuard::assertPersistedOwnerForUnlink($relation, $owner, $target);

		if ($exclusive || $target->isRemoved()) {
			$unlink = RowEffect::delete($target);
		} else {
			$nullOuterKeys = [];
			foreach ($relation->getOuterKeys() as $field) {
				$nullOuterKeys[(string) $field] = null;
			}
			$unlink = RowEffect::update($target, $nullOuterKeys);
		}

		return InverseOwnershipGuard::guardEffect($unlink, $relation, $owner);
	}
}
