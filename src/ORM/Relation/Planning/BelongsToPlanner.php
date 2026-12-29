<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Planning;

use function array_fill_keys;
use function array_key_exists;
use function array_keys;
use function array_map;
use function count;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Planning\ExpectedAffectedRows;
use function ON\Data\ORM\Relation\foreignKeyFieldMap;
use function ON\Data\ORM\Relation\planForeignKey;
use function ON\Data\ORM\Relation\relationOwnerCollection;
use function ON\Data\ORM\Support\collectionFieldRef;
use ON\Data\ORM\Write\ChangeSet;
use RuntimeException;
use function sprintf;

final readonly class BelongsToPlanner implements RelationPlannerInterface
{
	public function plan(RelationInterface $relation, RelationMutation $mutation, Attempt $attempt): void
	{
		if (! $relation instanceof BelongsToRelation) {
			throw new RuntimeException('BelongsToPlanner requires BelongsToRelation.');
		}

		$owner = $attempt->canonical($mutation->owner);
		$targets = array_map($attempt->canonical(...), $mutation->targets);
		if ($owner !== $mutation->owner || $targets !== $mutation->targets) {
			$mutation = new RelationMutation($mutation->action, $owner, $targets, $mutation->payload, $mutation->source);
		}

		$fk = foreignKeyFieldMap($relation, onOwner: true);
		$realized = $mutation->contribution($relation);

		if ($mutation->action === 'replace') {
			if ($mutation->targets === []) {
				if (! $relation->isNullable()) {
					throw new RuntimeException(sprintf(
						"Relation '%s.%s' cannot clear target by nulling foreign key because the relation is not nullable.",
						relationOwnerCollection($relation)->getName(),
						$relation->getName(),
					));
				}
				// clear() em BelongsTo: zera colunas FK usando a chave do dono mesmo sem autor carregado.
				// Se o vínculo atual é conhecido em memória, preserva guard com o valor conhecido.
				$child = $mutation->owner;
				$cs = ChangeSet::update($child)
					->set(array_fill_keys(array_keys($fk), null))
					->expect(ExpectedAffectedRows::zeroOrOne());
				$childFields = $attempt->fields($child);
				foreach (array_keys($fk) as $fkCol) {
					if (array_key_exists($fkCol, $childFields) && $childFields[$fkCol] !== null) {
						$cs->where(collectionFieldRef($child->collection, $fkCol)->eq($childFields[$fkCol]), 'relation.guard');
					}
				}
				$cmd = Command::fromChangeSet($cs)->realizes($realized);
				$attempt->addCommand($cmd);

				return;
			}
			if (count($mutation->targets) > 1) {
				throw new RuntimeException("BelongsTo relation '{$relation->getName()}' accepts at most one target.");
			}
			planForeignKey('link', $fk, $mutation->targets[0], $mutation->owner, $attempt, realized: $realized);

			return;
		}

		$parent = $mutation->targets[0] ?? throw new RuntimeException('BelongsTo mutation requires a target.');
		if ($mutation->action === 'unlink' && ! $relation->isNullable()) {
			throw new RuntimeException(sprintf(
				"Relation '%s.%s' cannot unlink target by nulling foreign key because the relation is not nullable.",
				relationOwnerCollection($relation)->getName(),
				$relation->getName(),
			));
		}

		planForeignKey(
			$mutation->action,
			$fk,
			$parent,
			$mutation->owner,
			$attempt,
			ownerRelation: $mutation->action === 'unlink' ? $relation->getName() : null,
			realized: $realized,
			unlinkOwner: $mutation->owner,
			unlinkTarget: $parent,
		);
	}
}
