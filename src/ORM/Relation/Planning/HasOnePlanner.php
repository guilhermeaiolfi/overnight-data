<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Planning;

use function array_keys;
use function array_values;
use function count;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\ExpectedAffectedRows;
use function ON\Data\ORM\Relation\foreignKeyFieldMap;
use function ON\Data\ORM\Relation\mapRefs;
use function ON\Data\ORM\Relation\planForeignKey;
use function ON\Data\ORM\Relation\planInverseForeignKeyUnlink;
use function ON\Data\ORM\Support\collectionFieldRef;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Database\Query\Expr;

final readonly class HasOnePlanner implements RelationPlannerInterface
{
	public function plan(RelationInterface $relation, RelationMutation $mutation, Attempt $attempt): void
	{
		if (! $relation instanceof HasOneRelation) {
			throw new RelationPersistenceException('HasOnePlanner requires HasOneRelation.');
		}

		if (count($mutation->targets) > 1) {
			throw new RelationPersistenceException("HasOne relation '{$relation->getName()}' accepts at most one target.");
		}

		$owner = $attempt->canonical($mutation->owner);
		$target = isset($mutation->targets[0]) ? $attempt->canonical($mutation->targets[0]) : null;
		if ($target === null && $mutation->action !== 'replace') {
			throw new RelationPersistenceException("HasOne relation '{$relation->getName()}' requires a target for {$mutation->action}.");
		}
		if ($target !== null && $target->collection !== $relation->getCollection()) {
			throw new RelationPersistenceException("HasOne relation '{$relation->getName()}' received a target from a different collection.");
		}

		$creatingOwner = $attempt->expectsNewInsert($owner);
		$baseline = null;
		if (! $creatingOwner) {
			$loaded = $attempt->follow($owner, $relation->resolveSchema());
			if ($loaded['coverage'] !== RelationLoadKnowledge::Full) {
				throw new RelationPersistenceException(
					"Relation '{$owner->collection->getName()}.{$relation->getName()}' requires a known baseline before changing an existing owner.",
				);
			}
			$baseline = $loaded['members'][0] ?? null;
		}

		if ($mutation->action === 'unlink') {
			if ($target !== $baseline) {
				throw new RelationPersistenceException("Cannot unlink target from HasOne relation '{$relation->getName()}': it does not belong to this owner.");
			}
			$target = null;
		}

		if ($baseline === $target) {
			return;
		}

		$fk = foreignKeyFieldMap($relation, onOwner: false);
		$ownerValues = mapRefs($owner, $fk, $attempt);
		$realized = $mutation->contribution($relation);
		$unlink = null;
		if ($baseline !== null) {
			$unlink = $attempt->unlinkCommandFor($owner, $relation->getName(), $baseline)
				?? planInverseForeignKeyUnlink($relation, $owner, $baseline, $fk, $realized, $attempt, ExpectedAffectedRows::exactly(1));
			$unlink->realizes($realized);
		}

		$link = null;
		if ($target !== null) {
			$link = planForeignKey('link', $fk, $owner, $target, $attempt, realized: $realized);
			if ($unlink !== null) {
				$link->after($unlink);
				$targetCreate = $attempt->primaryCommandFor($target);
				if ($targetCreate !== null && ! $targetCreate->isFrozen() && $targetCreate !== $link && $targetCreate->kind === ChangeOperation::Create) {
					$targetCreate->after($unlink);
				}
			}

			if ($link->kind !== ChangeOperation::Create) {
				$available = [];
				$owned = [];
				foreach ($ownerValues as $childColumn => $ownerValue) {
					$field = collectionFieldRef($target->collection, $childColumn);
					$available[] = $field->isNull();
					$owned[] = $field->eq($ownerValue);
				}
				$available[] = Expr::and(...$owned);
				$link->where(Expr::or(...$available), 'relation.guard')
					->expect(ExpectedAffectedRows::exactly(1));
			}
		}

		$deps = [];
		$ownerCmd = $attempt->primaryCommandFor($owner);
		if ($ownerCmd !== null && ! $ownerCmd->isFrozen() && $ownerCmd->kind === ChangeOperation::Create) {
			$deps[] = $ownerCmd;
		}
		if ($unlink !== null) {
			$deps[] = $unlink;
		}
		if ($link !== null) {
			$deps[] = $link;
		}
		$attempt->markCoverageOnCommit($relation->getCollection(), array_keys($fk), array_values($ownerValues), RelationLoadKnowledge::Full, $deps, owner: $owner);
	}
}
