<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Planning;

use function array_fill_keys;
use function array_keys;
use function count;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Planning\ExpectedAffectedRows;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\FieldRef;
use ON\Data\Record\RecordStore;
use RuntimeException;
use function sprintf;

final readonly class BelongsToPlanner implements RelationPlannerInterface
{
	public function plan(RelationInterface $relation, RelationMutation $mutation, Planning $planning): void
	{
		if (! $relation instanceof BelongsToRelation) {
			throw new RuntimeException('BelongsToPlanner requires BelongsToRelation.');
		}

		$fk = new ForeignKeyPlanner($relation, $planning, onOwner: true);

		if ($mutation->action === 'replace') {
			if ($mutation->targets === []) {
				if (! $relation->isNullable()) {
					throw new RuntimeException(sprintf(
						"Relation '%s.%s' cannot clear target by nulling foreign key because the relation is not nullable.",
						$relation->getRelationPath()->getSource()->getName(),
						$relation->getName(),
					));
				}
				// clear() on BelongsTo: null FK columns using the owner key even without a loaded parent.
				// When the current link is known in RecordStore, preserve a guard on the known value.
				$child = $mutation->owner;
				$cs = ChangeSet::update($child)
					->set(array_fill_keys(array_keys($fk->fields), null))
					->expect(ExpectedAffectedRows::zeroOrOne());
				foreach (array_keys($fk->fields) as $fkCol) {
					$field = $fkCol;
					if ($child->has($field) && $child->get($field) !== null) {
						$cs->where(FieldRef::forCollection($child->collection, $field)->eq($child->get($field)), 'relation.guard');
					}
				}
				$cmd = Command::fromChangeSet($cs);
				$planning->addCommand($cmd);

				return;
			}
			if (count($mutation->targets) > 1) {
				throw new RuntimeException("BelongsTo relation '{$relation->getName()}' accepts at most one target.");
			}
			$fk->link($mutation->targets[0], $mutation->owner);

			return;
		}

		$parent = $mutation->targets[0] ?? throw new RuntimeException('BelongsTo mutation requires a target.');
		if ($mutation->action === 'unlink' && ! $relation->isNullable()) {
			throw new RuntimeException(sprintf(
				"Relation '%s.%s' cannot unlink target by nulling foreign key because the relation is not nullable.",
				$relation->getRelationPath()->getSource()->getName(),
				$relation->getName(),
			));
		}

		if ($mutation->action === 'unlink') {
			$fk->unlink($parent, $mutation->owner);
		} else {
			$fk->link($parent, $mutation->owner);
		}
	}
}
