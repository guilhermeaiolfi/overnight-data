<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Planning;

use function array_diff;
use function array_diff_key;
use function array_flip;
use function array_key_exists;
use function array_keys;
use function array_replace;
use function count;
use function is_array;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Planning\ExpectedAffectedRows;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\FieldRef;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\Record\KeyTuple;
use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RelationCoverage;
use ON\Data\Record\ValueRef;
use ON\Database\Query\Expr;
use RuntimeException;

/** Stateless M:N Planner: ONLY plan(), zero state, zero clone, zero WeakMap. */
final readonly class ManyToManyPlanner implements RelationPlannerInterface
{
	public function plan(RelationInterface $relation, RelationMutation $mutation, Planning $planning): void
	{
		if (! $relation instanceof M2MRelation) {
			throw new RuntimeException('ManyToManyPlanner requires M2MRelation.');
		}


		match ($mutation->action) {
			'link' => $this->planLink($relation, $mutation, $planning, replacement: false),
			'unlink' => $this->planUnlink($relation, $mutation, $planning),
			'replace' => $this->planReplace($relation, $mutation, $planning),
		};
	}

	private function planLink(
		M2MRelation $relation,
		RelationMutation $mutation,
		Planning $planning,
		bool $replacement,
	): void {
		[$through, $ownerKey, $targetKey] = $this->endpoints($relation);
		$target = $mutation->targets[0] ?? throw new RuntimeException('M2M link requires a target.');
		$owner = $mutation->owner;
		$ownerUpdate = $planning->primaryCommandFor($owner);
		$targetUpdate = $planning->primaryCommandFor($target);
		$ownerPending = ($ownerUpdate?->getUpdatedInputs($ownerKey) ?? []);
		$targetPending = ($targetUpdate?->getUpdatedInputs($targetKey) ?? []);
		[$values, $agreements] = $this->mergeEndpointRefs($relation, $owner, $target, $ownerPending, $targetPending);

		// Unique endpoints identify a link even when the through row cannot enter the store.
		$endpoints = $values;
		if ($replacement) {
			// Bind both sides at execution, after any preceding endpoint updates.
			$endpoints = array_map($owner->ref(...), $ownerKey) + array_map($target->ref(...), $targetKey);
		}

		$rawDefaults = $relation->getMetadata('orm.default_pivot_values', []);
		/** @var array<string, mixed> $defaults */
		$defaults = is_array($rawDefaults) ? $rawDefaults : [];
		foreach (array_replace($defaults, $mutation->payload) as $col => $val) {
			if (array_key_exists($col, $values)) {
				throw new RuntimeException("Pivot payload/default cannot overwrite relation join key '{$col}'.");
			}
			$values[$col] = $val;
		}

		if (($replacement || ! $through->hasPrimaryKey()) && $this->identifiesMembership($through, $endpoints)) {
			$cmd = Command::link(new Record($through), $endpoints, array_diff_key($values, $endpoints));
			foreach ($agreements as [$field, $value]) {
				$cmd->requireSame($field, $value);
			}
			$planning->addCommand($cmd);
		} else {
			$cmd = $planning->upsert($through, $values, agreements: $agreements);
		}
		if ($cmd !== null) {
			if ($ownerUpdate !== null && $ownerPending !== []) {
				$cmd->after($ownerUpdate);
			}
			if ($targetUpdate !== null && $targetPending !== []) {
				$cmd->after($targetUpdate);
			}
		}
	}

	/** @return array{CollectionInterface, array<string, string>, array<string, string>} */
	private function endpoints(M2MRelation $relation): array
	{
		$pivot = $relation->resolveSchema();

		return [$pivot->target, $pivot->keys->reverse()->getMap(), $relation->getThrough()->getKeyPairing()->getMap()];
	}

	private function planUnlink(
		M2MRelation $relation,
		RelationMutation $mutation,
		Planning $planning,
	): void {
		[$through, $ownerKey, $targetKey] = $this->endpoints($relation);
		$target = $mutation->targets[0] ?? throw new RuntimeException('M2M unlink requires a target.');
		[$joinMap] = $this->mergeEndpointRefs($relation, $mutation->owner, $target, requireConfirmed: true);

		$pivot = $mutation->source instanceof RelationLink ? $mutation->source->occurrence : null;
		if ($pivot !== null) {
			$key = $pivot->getKey();
			if ($pivot->collection !== $through || $key === null || ($pivot = $planning->getRecords()->find($key)) === null) {
				throw new RuntimeException('Membership does not belong to this relation and session.');
			}
			foreach ($joinMap as $field => $value) {
				if (! $pivot->has($field) || $pivot->get($field) !== $value) {
					throw new RuntimeException('Membership does not match the relation endpoints.');
				}
			}
		} else {
			if (! $this->identifiesMembership($through, $joinMap)) {
				throw new RuntimeException("Ambiguous detach on '{$relation->getName()}'. Pass a loaded item with its own key or declare a unique endpoint key on '{$through->getName()}'.");
			}
			$pivot = $planning->getRecords()->findUnique($through, $joinMap);
		}
		$keyed = $pivot !== null;
		$cs = ChangeSet::delete($keyed ? $pivot : $through)->expect(ExpectedAffectedRows::zeroOrOne());
		$guards = $keyed ? array_diff_key($joinMap, array_flip($through->getPrimaryKey())) : $joinMap;
		foreach ($guards as $field => $value) {
			$cs->where(FieldRef::forCollection($through, $field)->eq($value), 'relation.guard');
		}

		$command = Command::fromChangeSet($cs);
		$planning->unlink($command, $mutation->owner, $relation->getName(), $target);
		foreach ([[$mutation->owner, $ownerKey], [$target, $targetKey]] as [$endpoint, $key]) {
			$update = $planning->primaryCommandFor($endpoint);
			if ($update !== null && ! $update->isFrozen() && $update->getUpdatedInputs($key) !== []) {
				$update->after($command);
			}
		}
	}

	private function planReplace(
		M2MRelation $relation,
		RelationMutation $mutation,
		Planning $planning,
	): void {
		[$through, $ownerKey, $targetKey] = $this->endpoints($relation);
		$nonSharedTarget = array_diff_key($targetKey, $ownerKey);
		if ($nonSharedTarget === []) {
			throw new RuntimeException("M2M relation '{$relation->getName()}' has no non-shared target key columns.");
		}

		$ownerRefs = array_map($mutation->owner->ref(...), $ownerKey);
		$coverage = RelationCoverage::Full;
		$toLink = [];
		foreach ($mutation->targets as $target) {
			[$join] = $this->mergeEndpointRefs($relation, $mutation->owner, $target);
			$unique ??= $this->identifiesMembership($through, $join);
			$fields = array_keys($join);
			$values = KeyTuple::extract($fields, $join);
			if (! $unique && $values !== null && ! $planning->getRecords()->query(new RecordSlice($through, $fields, $values))->isEmpty()) {
				// Retain every existing item and its attributes, including unseen siblings.
				$knownCoverage ??= $planning->getRecords()->query($through)->where($mutation->owner->references($ownerKey))->getCoverage();
				$coverage = $knownCoverage === RelationCoverage::Full ? RelationCoverage::Full : RelationCoverage::Partial;

				continue;
			}
			if (! $unique && ! $planning->isCreating($mutation->owner) && ! $planning->isCreating($target)) {
				throw new RuntimeException("Ambiguous replacement on '{$relation->getName()}'. Load the retained items or declare a unique endpoint key on '{$through->getName()}'.");
			}
			$toLink[] = $target;
		}

		$ownerConds = [];
		foreach ($ownerRefs as $pCol => $v) {
			$ownerConds[] = FieldRef::forCollection($through, $pCol)->eq($v);
		}

		$del = Command::derived(
			ChangeOperation::Delete,
			$through,
			ChangeSet::relational($mutation->owner),
			ownerConditions: $ownerConds,
			expectedRows: ExpectedAffectedRows::any(),
		);

		if ($mutation->targets !== []) {
			$orBranches = [];
			foreach ($mutation->targets as $t) {
				$andParts = [];
				foreach (array_map($t->ref(...), $nonSharedTarget) as $pCol => $v) {
					$andParts[] = $del->field($pCol)->eq($v);
				}
				$orBranches[] = count($andParts) === 1 ? $andParts[0] : Expr::and(...$andParts);
			}
			$keptPred = count($orBranches) === 1 ? $orBranches[0] : Expr::or(...$orBranches);
			$del->where(Expr::not($keptPred), 'relation.replace_except');
		}

		$planning->addCommand($del);

		foreach ($toLink as $t) {
			$this->planLink($relation, RelationMutation::link($mutation->owner, $t, $mutation->payload), $planning, replacement: true);
		}

		if ($through->hasPrimaryKey()) {
			$planning->coverage($through, $ownerRefs, $coverage);
		}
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
		array $ownerPending = [],
		array $targetPending = [],
		bool $requireConfirmed = false,
	): array {
		[$through, $ownerKey, $targetKey] = $this->endpoints($relation);
		$values = $owner->references($ownerKey);
		$agreements = [];
		foreach ($ownerPending as $col => $_) {
			$values[$col] = $owner->ref($ownerKey[$col]);
		}

		foreach ($target->references($targetKey) as $col => $val) {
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
