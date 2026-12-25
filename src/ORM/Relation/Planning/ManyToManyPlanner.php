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
use function is_int;
use function is_string;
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
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Record\ValueRef;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Database\Query\Expr;
use RuntimeException;

/** Stateless M:N Planner: ONLY plan(), zero state, zero clone, zero WeakMap. */
final readonly class ManyToManyPlanner implements RelationPlannerInterface
{
	public function plan(RelationInterface $relation, RelationMutation $mutation, RecordStore $memory, Attempt $attempt): void
	{
		if (! $relation instanceof M2MRelation) {
			throw new RuntimeException('ManyToManyPlanner requires M2MRelation.');
		}

		$realized = $mutation->contribution($relation);

		match ($mutation->action) {
			'link' => $this->planLink($relation, $mutation, $attempt, ignoreIfExists: false, realized: $realized),
			'unlink' => $this->planUnlink($relation, $mutation, $memory, $attempt, realized: $realized),
			'replace' => $this->planReplace($relation, $mutation, $memory, $attempt, realized: $realized),
		};
	}

	private function planLink(
		M2MRelation $relation,
		RelationMutation $mutation,
		Attempt $attempt,
		bool $ignoreIfExists,
		RelationLink|RelationReplace $realized,
	): void {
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
		[$values, $agreements] = $this->mergeEndpointRefs($relation, $owner, $target, $ownerPending, $targetPending);

		$rawDefaults = $relation->getMetadata('orm.default_pivot_values', []);
		/** @var array<string, mixed> $defaults */
		$defaults = is_array($rawDefaults) ? $rawDefaults : [];
		foreach (array_replace($defaults, $mutation->payload) as $col => $val) {
			if (array_key_exists($col, $values)) {
				throw new RuntimeException("Pivot payload/default cannot overwrite relation join key '{$col}'.");
			}
			$values[$col] = $val;
		}

		$beforeCount = count($attempt->commands());
		$pivot = $attempt->upsertInsert($through, $values, agreements: $agreements, ignoreIfExists: $ignoreIfExists);
		$commands = $attempt->commands();
		$cmd = count($commands) > $beforeCount
			? $commands[count($commands) - 1]
			: $attempt->primaryCommandFor($pivot);
		if (
			$cmd !== null
			&& ! $cmd->isFrozen()
			&& (count($commands) > $beforeCount || $cmd->kind === ChangeOperation::Create)
		) {
			$cmd->realizes($realized);
			if ($ownerUpdate !== null && $ownerPending !== []) {
				$cmd->after($ownerUpdate);
			}
			if ($targetUpdate !== null && $targetPending !== []) {
				$cmd->after($targetUpdate);
			}
		}
	}

	private function planUnlink(
		M2MRelation $relation,
		RelationMutation $mutation,
		RecordStore $memory,
		Attempt $attempt,
		RelationLink|RelationReplace $realized,
	): void {
		['through' => $through, 'ownerKey' => $ownerKey, 'targetKey' => $targetKey] = m2mFieldMaps(
			$relation->resolveSchema(),
			$relation->getThrough()->resolveSchema(),
		);
		$target = $mutation->targets[0] ?? throw new RuntimeException('M2M unlink requires a target.');
		[$joinMap] = $this->mergeEndpointRefs($relation, $mutation->owner, $target, requireConfirmed: true);

		$pivot = $realized instanceof RelationLink ? $realized->occurrence : null;
		if ($pivot !== null) {
			if ($pivot->collection !== $through || ! $pivot->hasKey() || $memory->find($pivot->key()) !== $pivot) {
				throw new RuntimeException('Membership does not belong to this relation and session.');
			}
			foreach ($joinMap as $field => $value) {
				if (! $pivot->has($field) || $pivot->get($field) !== $value) {
					throw new RuntimeException('Membership does not match the relation endpoints.');
				}
			}
		}
		$pivot ??= $memory->findMatchingUnique($through, $joinMap);
		if ($pivot !== null) {
			$cs = ChangeSet::delete($pivot)->expect(ExpectedAffectedRows::zeroOrOne());
			$guards = array_diff_key($joinMap, array_flip(collectionPrimaryKey($through)));
			foreach ($guards as $gCol => $gVal) {
				$cs->where(collectionFieldRef($through, $gCol)->eq($gVal), 'relation.guard');
			}
		} else {
			$cs = ChangeSet::delete($through)->expect(ExpectedAffectedRows::zeroOrOne());
			foreach ($joinMap as $col => $val) {
				$cs->where(collectionFieldRef($through, $col)->eq($val), 'relation.guard');
			}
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
		RecordStore $memory,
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

		// A default insert can create a second occurrence when the endpoints do not identify the pivot.
		$hasExtraKey = array_diff(collectionPrimaryKey($through), array_keys($ownerKey + $targetKey)) !== [];
		$toLink = [];
		foreach ($mutation->targets as $target) {
			[$join] = $this->mergeEndpointRefs($relation, $mutation->owner, $target);
			if ($hasExtraKey && $this->hasMembership($memory, $through, $join)) {
				continue;
			}
			$toLink[] = $target;
		}

		$ownerRefs = mapRefs($mutation->owner, $ownerKey);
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
				foreach (mapRefs($t, $nonSharedTarget) as $pCol => $v) {
					$andParts[] = $del->field($pCol)->eq($v);
				}
				$orBranches[] = count($andParts) === 1 ? $andParts[0] : Expr::and(...$andParts);
			}
			$keptPred = count($orBranches) === 1 ? $orBranches[0] : Expr::or(...$orBranches);
			$del->where(Expr::not($keptPred), 'relation.replace_except');
		}

		$attempt->addCommand($del);

		foreach ($toLink as $t) {
			$this->planLink($relation, RelationMutation::link($mutation->owner, $t, $mutation->payload), $attempt, ignoreIfExists: true, realized: $realized);
		}

		$attempt->markCoverageOnCommit($through, array_keys($ownerKey), array_values($ownerRefs), RelationCoverage::Full);
	}

	/** @param array<string, mixed> $join */
	private function hasMembership(RecordStore $memory, CollectionInterface $through, array $join): bool
	{
		$values = [];
		foreach ($join as $value) {
			if (! is_int($value) && ! is_string($value)) {
				return false;
			}
			$values[] = $value;
		}

		return $memory->findBy($through, array_keys($join), $values) !== [];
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
		array $ownerPending = [],
		array $targetPending = [],
		bool $requireConfirmed = false,
	): array {
		['through' => $through, 'ownerKey' => $ownerKey, 'targetKey' => $targetKey] = m2mFieldMaps(
			$relation->resolveSchema(),
			$relation->getThrough()->resolveSchema(),
		);
		$values = mapRefs($owner, $ownerKey);
		$agreements = [];
		foreach ($ownerPending as $col => $_) {
			$values[$col] = $owner->ref($ownerKey[$col]);
		}

		foreach (mapRefs($target, $targetKey) as $col => $val) {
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
