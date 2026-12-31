<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Planning;

use function count;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Planning\ExpectedAffectedRows;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\FieldRef;
use ON\Data\ORM\Write\RelationMutationInterface;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\ORM\Write\RelationUnlink;
use ON\Data\Record\RelationCoverage;
use ON\Database\Query\Expr;

final readonly class HasOnePlanner implements RelationPlannerInterface
{
	public function plan(RelationInterface $relation, RelationMutationInterface $mutation, Planning $planning): void
	{
		if (! $relation instanceof HasOneRelation) {
			throw new RelationPersistenceException('HasOnePlanner requires HasOneRelation.');
		}

		$targets = $mutation->getTargets();
		if (count($targets) > 1) {
			throw new RelationPersistenceException("HasOne relation '{$relation->getName()}' accepts at most one target.");
		}

		$owner = $planning->getCurrent($mutation->getOwner());
		$target = isset($targets[0]) ? $planning->getCurrent($targets[0]) : null;
		if ($target === null && ! $mutation instanceof RelationReplace) {
			throw new RelationPersistenceException("HasOne relation '{$relation->getName()}' requires a target for this operation.");
		}
		if ($target !== null && $target->collection !== $relation->getCollection()) {
			throw new RelationPersistenceException("HasOne relation '{$relation->getName()}' received a target from a different collection.");
		}

		$creatingOwner = $planning->isCreating($owner);
		$baseline = null;
		if (! $creatingOwner) {
			$loaded = $planning->getRecords()->follow($owner, $relation->resolveSchema());
			if ($loaded['coverage'] !== RelationCoverage::Full) {
				throw new RelationPersistenceException(
					"Relation '{$owner->collection->getName()}.{$relation->getName()}' requires a known baseline before changing an existing owner.",
				);
			}
			$baseline = $loaded['members'][0] ?? null;
		}

		if ($mutation instanceof RelationUnlink) {
			if ($target->getIdentity() !== $baseline?->getIdentity()) {
				throw new RelationPersistenceException("Cannot unlink target from HasOne relation '{$relation->getName()}': it does not belong to this owner.");
			}
			$target = null;
		}

		if ($baseline?->getIdentity() === $target?->getIdentity()) {
			return;
		}

		$fk = new ForeignKeyPlanner($relation, $planning);
		$ownerValues = $owner->references($fk->fields);
		$unlink = null;
		if ($baseline !== null) {
			$unlink = $planning->reuseUnlink($owner, $relation->getName(), $baseline)
				?? $fk->unlink($owner, $baseline, ExpectedAffectedRows::exactly(1));
		}

		if ($target !== null) {
			$link = $mutation instanceof RelationReplace
				? $planning->link($target, static fn () => $fk->link($owner, $target))
				: $fk->link($owner, $target);
			if ($unlink !== null) {
				$link->after($unlink);
			}

			if ($link->kind !== ChangeOperation::Create) {
				$available = [];
				$owned = [];
				foreach ($ownerValues as $childColumn => $ownerValue) {
					$field = FieldRef::forCollection($target->collection, $childColumn);
					$available[] = $field->isNull();
					$owned[] = $field->eq($ownerValue);
				}
				$available[] = Expr::and(...$owned);
				$link->where(Expr::or(...$available), 'relation.guard')
					->expect(ExpectedAffectedRows::exactly(1));
			}
		}
	}
}
