<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Planning;

use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function in_array;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Planning\ExpectedAffectedRows;
use function ON\Data\ORM\Relation\foreignKeyFieldMap;
use function ON\Data\ORM\Relation\inverseOwnerForeignKeyValues;
use function ON\Data\ORM\Relation\planForeignKey;
use function ON\Data\ORM\Relation\planInverseForeignKeyUnlink;
use function ON\Data\ORM\Relation\relationOwnerCollection;
use function ON\Data\ORM\Support\collectionFieldRef;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\Record\Record;
use ON\Data\Record\ValueRef;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Database\Query\Expr;
use RuntimeException;
use function spl_object_id;
use function sprintf;

final readonly class HasManyPlanner implements RelationPlannerInterface
{
	public function plan(RelationInterface $relation, RelationMutation $mutation, Attempt $attempt): void
	{
		if (! $relation instanceof HasManyRelation) {
			throw new RuntimeException('HasManyPlanner requires HasManyRelation.');
		}

		$fk = foreignKeyFieldMap($relation, onOwner: false);
		$realized = $mutation->contribution($relation);
		$exclusive = $relation->isExclusive();
		$nullable = $relation->isNullable();

		$owner = $attempt->canonical($mutation->owner);
		$targets = array_map($attempt->canonical(...), $mutation->targets);
		if ($owner !== $mutation->owner || $targets !== $mutation->targets) {
			$mutation = new RelationMutation($mutation->action, $owner, $targets, $mutation->payload, $mutation->source);
		}

		if ($mutation->action === 'replace') {
			$this->planReplace($relation, $mutation, $fk, $exclusive, $nullable, $realized, $attempt);

			return;
		}

		$child = $mutation->targets[0] ?? throw new RuntimeException('HasMany mutation requires a target.');

		if ($mutation->action === 'unlink') {
			planInverseForeignKeyUnlink($relation, $mutation->owner, $child, $fk, $realized, $attempt);

			return;
		}

		planForeignKey($mutation->action, $fk, $mutation->owner, $child, $attempt, $relation->getName(), realized: $realized);
	}

	/** @param array<string, string> $fk */
	private function planReplace(
		HasManyRelation $relation,
		RelationMutation $mutation,
		array $fk,
		bool $exclusive,
		bool $nullable,
		RelationLink|RelationReplace $realized,
		Attempt $attempt,
	): void {
		$owner = $mutation->owner;
		$childCol = $relation->getCollection();
		$targets = self::deduplicateRecords($mutation->targets);
		$fkMap = inverseOwnerForeignKeyValues($relation, $owner, $fk, $attempt, allowUnpersisted: true);

		if (! $exclusive && ! $nullable) {
			$this->assertNoRemovalsForRequiredReplace($relation, $owner, $targets, $fkMap, $attempt);
			$deps = [];
			$ownerCmd = $attempt->primaryCommandFor($owner);
			if ($ownerCmd !== null && ! $ownerCmd->isFrozen() && $ownerCmd->kind === ChangeOperation::Create) {
				$deps[] = $ownerCmd;
			}
			foreach ($targets as $child) {
				$deps[] = planForeignKey('link', $fk, $owner, $child, $attempt, realized: $realized);
			}
			$attempt->markCoverageOnCommit($childCol, array_keys($fk), array_values($fkMap), RelationCoverage::Full, $deps, owner: $owner);

			return;
		}

		$ownerConds = [];
		foreach ($fkMap as $fkCol => $ownerVal) {
			$ownerConds[] = collectionFieldRef($childCol, $fkCol)->eq($ownerVal);
		}

		$removeCmd = Command::derived(
			$exclusive ? ChangeOperation::Delete : ChangeOperation::Update,
			$childCol,
			ChangeSet::relational($owner, Origin::User),
			ownerConditions: $ownerConds,
			expectedRows: ExpectedAffectedRows::any(),
		)->realizes($realized);

		if (! $exclusive) {
			foreach (array_keys($fk) as $fkCol) {
				$removeCmd->values->set($fkCol, null, Origin::Inferred);
			}
		}

		if ($targets !== []) {
			$pkFields = $childCol->hasPrimaryKey() ? $childCol->getPrimaryKey() : [];
			if ($pkFields === []) {
				throw new RuntimeException(sprintf(
					"HasMany replace on '%s.%s' requires target collection '%s' to define a primary key.",
					relationOwnerCollection($relation)->getName(),
					$relation->getName(),
					$childCol->getName(),
				));
			}
			$orBranches = [];
			foreach ($targets as $target) {
				if (count($pkFields) === 1) {
					$orBranches[] = $removeCmd->field($pkFields[0])->eq($target->ref($pkFields[0]));
				} else {
					$andParts = [];
					foreach ($pkFields as $pkField) {
						$andParts[] = $removeCmd->field($pkField)->eq($target->ref($pkField));
					}
					$orBranches[] = Expr::and(...$andParts);
				}
			}
			$keptPred = count($orBranches) === 1 ? $orBranches[0] : Expr::or(...$orBranches);
			$removeCmd->where(Expr::not($keptPred), 'relation.replace_except');
		}

		$attempt->addCommand($removeCmd);

		$deps = [$removeCmd];
		$ownerCmd = $attempt->primaryCommandFor($owner);
		if ($ownerCmd !== null && ! $ownerCmd->isFrozen() && $ownerCmd->kind === ChangeOperation::Create) {
			$deps[] = $ownerCmd;
		}
		foreach ($targets as $child) {
			$deps[] = planForeignKey('link', $fk, $owner, $child, $attempt, realized: $realized);
		}

		$attempt->markCoverageOnCommit($childCol, array_keys($fk), array_values($fkMap), RelationCoverage::Full, $deps, owner: $owner);
	}

	/**
	 * For non-exclusive non-nullable HasMany, replace() must never null FKs.
	 * It is allowed only when it can be proved that zero existing children are removed
	 * (either a brand-new owner being created, or a Full-coverage slice in memory where
	 * every current member is kept, deleted, or reassigned to another non-null owner).
	 *
	 * @param list<Record> $keptTargets
	 * @param array<string, mixed> $fkMap
	 */
	private function assertNoRemovalsForRequiredReplace(
		HasManyRelation $relation,
		Record $owner,
		array $keptTargets,
		array $fkMap,
		Attempt $attempt,
	): void {
		if ($attempt->expectsNewInsert($owner)) {
			return;
		}

		$loaded = $attempt->follow($owner, $relation->resolveSchema());
		if ($loaded['coverage'] !== RelationCoverage::Full) {
			throw new RuntimeException(sprintf(
				"Relation '%s.%s' cannot replace targets by nulling foreign keys because the relation is not nullable and current membership is not fully known.",
				relationOwnerCollection($relation)->getName(),
				$relation->getName(),
			));
		}

		foreach ($loaded['members'] as $member) {
			if (in_array($member, $keptTargets, true)) {
				continue;
			}
			if (self::isRemovedOrReassignedInAttempt($member, $owner, $fkMap, $attempt)) {
				continue;
			}

			throw new RuntimeException(sprintf(
				"Relation '%s.%s' cannot replace targets by nulling foreign keys because the relation is not nullable.",
				relationOwnerCollection($relation)->getName(),
				$relation->getName(),
			));
		}
	}

	/** @param array<string, mixed> $ownerFkMap */
	private static function isRemovedOrReassignedInAttempt(
		Record $member,
		Record $owner,
		array $ownerFkMap,
		Attempt $attempt,
	): bool {
		$cmd = $attempt->primaryCommandFor($member);
		if ($cmd === null || $cmd->isFrozen()) {
			return false;
		}
		if ($cmd->kind === ChangeOperation::Delete || $cmd->source->operation === ChangeOperation::Delete) {
			return true;
		}
		if ($cmd->kind !== ChangeOperation::Update) {
			return false;
		}

		$memberFields = $attempt->fields($member);
		$differsFromOwner = false;
		foreach ($ownerFkMap as $fkCol => $ownerVal) {
			if (! $cmd->values->has($fkCol)) {
				if (! array_key_exists($fkCol, $memberFields) || $memberFields[$fkCol] === null) {
					return false;
				}

				continue;
			}
			$nextVal = $cmd->values->get($fkCol);
			if ($nextVal === null) {
				return false;
			}
			if ($nextVal instanceof ValueRef) {
				if ($attempt->canonical($nextVal->record) !== $owner) {
					$differsFromOwner = true;
				}
			} elseif ($nextVal !== $ownerVal) {
				$differsFromOwner = true;
			}
		}

		return $differsFromOwner;
	}

	/**
	 * @param list<Record> $records
	 * @return list<Record>
	 */
	private static function deduplicateRecords(array $records): array
	{
		$seen = [];
		$unique = [];
		foreach ($records as $record) {
			$oid = spl_object_id($record);
			if (! isset($seen[$oid])) {
				$seen[$oid] = true;
				$unique[] = $record;
			}
		}

		return $unique;
	}
}
