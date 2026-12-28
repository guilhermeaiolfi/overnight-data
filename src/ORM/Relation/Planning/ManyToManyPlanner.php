<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Planning;

use function array_diff;
use function array_diff_key;
use function array_flip;
use function array_key_exists;
use function array_keys;
use function array_replace;
use function array_values;
use function count;
use function is_array;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Planning\ExpectedAffectedRows;
use function ON\Data\ORM\Relation\m2mFieldMaps;
use function ON\Data\ORM\Relation\mapRefs;
use function ON\Data\ORM\Relation\pendingJoinInputs;
use function ON\Data\ORM\Support\collectionFieldRef;
use function ON\Data\ORM\Support\collectionPrimaryKey;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationReplace;
use function ON\Data\Record\extractKeyTuple;
use ON\Data\Record\Record;
use ON\Data\Record\ValueRef;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Database\Query\Expr;
use RuntimeException;

/** Stateless M:N Planner: ONLY plan(), zero state, zero clone, zero WeakMap. */
final readonly class ManyToManyPlanner implements RelationPlannerInterface
{
	public function plan(RelationInterface $relation, RelationMutation $mutation, Attempt $attempt): void
	{
		if (! $relation instanceof M2MRelation) {
			throw new RuntimeException('ManyToManyPlanner requires M2MRelation.');
		}

		$realized = $mutation->contribution($relation);

		match ($mutation->action) {
			'link' => $this->planLink($relation, $mutation, $attempt, ignoreIfExists: false, realized: $realized),
			'unlink' => $this->planUnlink($relation, $mutation, $attempt, realized: $realized),
			'replace' => $this->planReplace($relation, $mutation, $attempt, realized: $realized),
		};
	}

	private function planLink(
		M2MRelation $relation,
		RelationMutation $mutation,
		Attempt $attempt,
		bool $ignoreIfExists,
		RelationLink|RelationReplace $realized,
		?Command $afterDelete = null,
	): ?Command {
		['through' => $through, 'ownerKey' => $ownerKey, 'targetKey' => $targetKey] = m2mFieldMaps(
			$relation->resolveSchema(),
			$relation->getThrough()->resolveSchema(),
		);
		$target = $mutation->targets[0] ?? throw new RuntimeException('M2M link requires a target.');
		$owner = $mutation->owner;
		$ownerUpdate = $attempt->primaryCommandFor($owner);
		$targetUpdate = $attempt->primaryCommandFor($target);
		$ownerPending = pendingJoinInputs($ownerUpdate, $ownerKey);
		$targetPending = pendingJoinInputs($targetUpdate, $targetKey);
		[$values, $agreements] = $this->mergeEndpointRefs($relation, $owner, $target, $attempt, $ownerPending, $targetPending);
		$endpointValues = $values;

		$rawDefaults = $relation->getMetadata('orm.default_pivot_values', []);
		/** @var array<string, mixed> $defaults */
		$defaults = is_array($rawDefaults) ? $rawDefaults : [];
		foreach (array_replace($defaults, $mutation->payload) as $col => $val) {
			if (array_key_exists($col, $values)) {
				throw new RuntimeException("Pivot payload/default cannot overwrite relation join key '{$col}'.");
			}
			$values[$col] = $val;
		}

		$hasDoomedOwnerMatch = false;
		$nonDoomed = null;
		if ($afterDelete !== null) {
			$ownerTuple = extractKeyTuple(array_keys($ownerKey), $endpointValues);
			foreach ($through->getUniqueKeys() as $uk) {
				$tuple = extractKeyTuple($uk, $values);
				if ($tuple === null) {
					continue;
				}
				$existing = $attempt->findUnique($through, $uk, $tuple);
				if ($existing === null) {
					continue;
				}
				if ($ownerTuple !== null && extractKeyTuple(array_keys($ownerKey), $attempt->fields($existing)) === $ownerTuple) {
					$hasDoomedOwnerMatch = true;

					continue;
				}
				if ($nonDoomed !== null && $nonDoomed !== $existing) {
					throw new RuntimeException("Ambiguous unique key match on '{$through->getName()}'.");
				}
				$nonDoomed = $existing;
			}
		}

		if ($hasDoomedOwnerMatch && $afterDelete !== null) {
			if ($nonDoomed !== null) {
				$updatePayload = array_diff_key(array_replace($endpointValues, $mutation->payload), array_flip(collectionPrimaryKey($through)));
				$cmd = Command::fromChangeSet(ChangeSet::update($nonDoomed)->set($updatePayload))->after($afterDelete);
			} else {
				$cmd = Command::fromChangeSet(ChangeSet::create(new Record($through))->set($values))->after($afterDelete);
				if ($ignoreIfExists) {
					$cmd->ignoreIfExists(true);
				}
			}
			foreach ($agreements as [$col, $expected]) {
				$cmd->requireSame($col, $expected);
			}
			$attempt->addCommand($cmd);
		} else {
			$cmd = $attempt->upsertInsertCommand($through, $values, agreements: $agreements, ignoreIfExists: $ignoreIfExists);
			if ($afterDelete !== null && $cmd !== null && $cmd->kind === ChangeOperation::Create) {
				$cmd->after($afterDelete);
			}
		}

		if ($cmd !== null) {
			$cmd->realizes($realized);
			if ($ownerUpdate !== null && $ownerPending !== []) {
				$cmd->after($ownerUpdate);
			}
			if ($targetUpdate !== null && $targetPending !== []) {
				$cmd->after($targetUpdate);
			}
			if ($ignoreIfExists && $cmd->kind === ChangeOperation::Create && $cmd->ignoresIfExists()) {
				$hasPartialUnique = false;
				foreach ($through->getUniqueKeys() as $uk) {
					if (array_diff($uk, array_keys($endpointValues)) === [] && array_diff_key($endpointValues, array_flip($uk)) !== []) {
						$hasPartialUnique = true;

						break;
					}
				}
				if ($hasPartialUnique) {
					$updateValues = array_diff_key(array_replace($endpointValues, $mutation->payload), array_flip(collectionPrimaryKey($through)));
					if ($updateValues !== []) {
						$pivotRecord = $cmd->record();
						if (! $through->hasPrimaryKey() || $pivotRecord === null) {
							throw new RuntimeException("Cannot safely ignore-insert pivot '{$through->getName()}' with partial unique key without a primary key.");
						}
						$update = Command::fromChangeSet(ChangeSet::update($pivotRecord)->set($updateValues))->after($cmd)->realizes($realized);
						foreach ($agreements as [$col, $expected]) {
							$update->requireSame($col, $expected);
						}
						if ($ownerUpdate !== null && $ownerPending !== []) {
							$update->after($ownerUpdate);
						}
						if ($targetUpdate !== null && $targetPending !== []) {
							$update->after($targetUpdate);
						}
						$attempt->addCommand($update);

						return $update;
					}
				}
			}
		}

		return $cmd;
	}

	private function planUnlink(
		M2MRelation $relation,
		RelationMutation $mutation,
		Attempt $attempt,
		RelationLink|RelationReplace $realized,
	): void {
		['through' => $through, 'ownerKey' => $ownerKey, 'targetKey' => $targetKey] = m2mFieldMaps(
			$relation->resolveSchema(),
			$relation->getThrough()->resolveSchema(),
		);
		$target = $mutation->targets[0] ?? throw new RuntimeException('M2M unlink requires a target.');
		[$joinMap] = $this->mergeEndpointRefs($relation, $mutation->owner, $target, $attempt, requireConfirmed: true);

		$pivot = $realized instanceof RelationLink ? $realized->occurrence : null;
		if ($pivot !== null) {
			$pivotKey = $attempt->provisionalKey($pivot);
			if ($pivot->collection !== $through || $pivotKey === null || $attempt->findMatchingUnique($through, $pivotKey->getValues()) !== $pivot) {
				throw new RuntimeException('Membership does not belong to this relation and session.');
			}
			$pivotFields = $attempt->fields($pivot);
			foreach ($joinMap as $field => $value) {
				if (! array_key_exists($field, $pivotFields) || $pivotFields[$field] !== $value) {
					throw new RuntimeException('Membership does not match the relation endpoints.');
				}
			}
		} else {
			if (! $this->identifiesMembership($through, $joinMap)) {
				throw new RuntimeException("Ambiguous detach on '{$relation->getName()}'. Pass a loaded item with its own key or declare a unique endpoint key on '{$through->getName()}'.");
			}
			$pivot = $attempt->findMatchingUnique($through, $joinMap);
		}
		// A unique index may locate an unkeyed record. Only a primary key permits a record command.
		$keyed = $pivot !== null && $attempt->provisionalKey($pivot) !== null;
		$cs = ChangeSet::delete($keyed ? $pivot : $through)->expect(ExpectedAffectedRows::zeroOrOne());
		$guards = $keyed ? array_diff_key($joinMap, array_flip(collectionPrimaryKey($through))) : $joinMap;
		foreach ($guards as $field => $value) {
			$cs->where(collectionFieldRef($through, $field)->eq($value), 'relation.guard');
		}

		$command = Command::fromChangeSet($cs)->realizes($realized);
		$attempt->addUnlinkCommand($command, $mutation->owner, $relation->getName(), $target);
		foreach ([[$mutation->owner, $ownerKey], [$target, $targetKey]] as [$endpoint, $key]) {
			$update = $attempt->primaryCommandFor($endpoint);
			if ($update !== null && ! $update->isFrozen() && pendingJoinInputs($update, $key) !== []) {
				$update->after($command);
			}
		}
	}

	private function planReplace(
		M2MRelation $relation,
		RelationMutation $mutation,
		Attempt $attempt,
		RelationLink|RelationReplace $realized,
	): void {
		['through' => $through, 'ownerKey' => $ownerKey, 'targetKey' => $targetKey] = m2mFieldMaps(
			$relation->resolveSchema(),
			$relation->getThrough()->resolveSchema(),
		);
		$nonSharedTarget = array_diff_key($targetKey, $ownerKey);
		if ($nonSharedTarget === []) {
			throw new RuntimeException("M2M relation '{$relation->getName()}' has no non-shared target key columns.");
		}

		$ownerRefs = mapRefs($mutation->owner, $ownerKey, $attempt);
		$coverage = RelationCoverage::Full;
		$toLink = [];
		foreach ($mutation->targets as $target) {
			[$join] = $this->mergeEndpointRefs($relation, $mutation->owner, $target, $attempt);
			$unique ??= $this->identifiesMembership($through, $join);
			$fields = array_keys($join);
			$values = extractKeyTuple($fields, $join);
			if ($values !== null && $attempt->findBy($through, $fields, $values) !== []) {
				// Retain every existing item and its attributes, including unseen siblings.
				if (! $unique) {
					$ownerTuple = extractKeyTuple(array_keys($ownerKey), $ownerRefs);
					$knownCoverage ??= $ownerTuple !== null
						? $attempt->coverage($through, array_keys($ownerKey), $ownerTuple)
						: RelationCoverage::Unknown;
					$coverage = $knownCoverage === RelationCoverage::Full ? RelationCoverage::Full : RelationCoverage::Partial;
				}

				continue;
			}
			if (! $unique && ! $attempt->expectsNewInsert($mutation->owner) && ! $attempt->expectsNewInsert($target)) {
				throw new RuntimeException("Ambiguous replacement on '{$relation->getName()}'. Load the retained items or declare a unique endpoint key on '{$through->getName()}'.");
			}
			$toLink[] = $target;
		}

		$ownerConds = [];
		foreach ($ownerRefs as $pCol => $v) {
			$ownerConds[] = collectionFieldRef($through, $pCol)->eq($v);
		}

		$del = Command::derived(
			ChangeOperation::Delete,
			$through,
			ChangeSet::relational($mutation->owner),
			ownerConditions: $ownerConds,
			expectedRows: ExpectedAffectedRows::any(),
		)->realizes($realized);

		if ($mutation->targets !== []) {
			$orBranches = [];
			foreach ($mutation->targets as $t) {
				$andParts = [];
				foreach (mapRefs($t, $nonSharedTarget, $attempt) as $pCol => $v) {
					$andParts[] = $del->field($pCol)->eq($v);
				}
				$orBranches[] = count($andParts) === 1 ? $andParts[0] : Expr::and(...$andParts);
			}
			$keptPred = count($orBranches) === 1 ? $orBranches[0] : Expr::or(...$orBranches);
			$del->where(Expr::not($keptPred), 'relation.replace_except');
		}

		$attempt->addCommand($del);

		$deps = [$del];
		$ownerCmd = $attempt->primaryCommandFor($mutation->owner);
		if ($ownerCmd !== null && ! $ownerCmd->isFrozen() && $ownerCmd->kind === ChangeOperation::Create) {
			$deps[] = $ownerCmd;
		}
		foreach ($toLink as $t) {
			$cmd = $this->planLink($relation, RelationMutation::link($mutation->owner, $t, $mutation->payload), $attempt, ignoreIfExists: true, realized: $realized, afterDelete: $del);
			if ($cmd !== null) {
				$deps[] = $cmd;
			}
		}

		$attempt->markCoverageOnCommit($through, array_keys($ownerKey), array_values($ownerRefs), $coverage, $deps, owner: $mutation->owner);
	}

	/** A single observed match cannot establish uniqueness, especially on a page. */
	private function identifiesMembership(CollectionInterface $through, array $join): bool
	{
		$fields = array_keys($join);
		foreach ($through->getUniqueKeys() as $key) {
			if (array_diff($key, $fields) === []) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, string> $ownerPending
	 * @param array<string, string> $targetPending
	 * @return array{0: array<string, mixed>, 1: list<array{0: string, 1: mixed}>}
	 */
	private function mergeEndpointRefs(
		M2MRelation $relation,
		Record $owner,
		Record $target,
		Attempt $attempt,
		array $ownerPending = [],
		array $targetPending = [],
		bool $requireConfirmed = false,
	): array {
		['through' => $through, 'ownerKey' => $ownerKey, 'targetKey' => $targetKey] = m2mFieldMaps(
			$relation->resolveSchema(),
			$relation->getThrough()->resolveSchema(),
		);
		$values = mapRefs($owner, $ownerKey, $attempt);
		$agreements = [];
		foreach ($ownerPending as $col => $_) {
			$values[$col] = $owner->ref($ownerKey[$col]);
		}

		foreach (mapRefs($target, $targetKey, $attempt) as $col => $val) {
			if (isset($targetPending[$col])) {
				$val = $target->ref($targetKey[$col]);
			}
			if (array_key_exists($col, $values)) {
				$existing = $values[$col];
				if (! $existing instanceof ValueRef && ! $val instanceof ValueRef) {
					if ($existing !== $val) {
						throw new RuntimeException("Shared column agreement failed on '{$through->getName()}.{$col}'.");
					}
				} else {
					$agreements[] = [$col, $val];
				}
			} else {
				$values[$col] = $val;
			}
		}

		if ($requireConfirmed) {
			foreach ($values as $col => $val) {
				if ($val instanceof ValueRef || $val === null) {
					throw new RuntimeException("Cannot unlink '{$relation->getName()}' without confirmed join key '{$col}'.");
				}
			}
			if ($agreements !== []) {
				throw new RuntimeException("Cannot unlink '{$relation->getName()}' with unconfirmed shared key.");
			}
		}

		return [$values, $agreements];
	}
}
