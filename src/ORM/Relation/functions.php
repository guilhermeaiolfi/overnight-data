<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use function array_fill_keys;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function is_int;
use function is_string;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Planning\ExpectedAffectedRows;
use ON\Data\ORM\Relation\Loading\RowIndexInterface;
use function ON\Data\ORM\Support\collectionFieldColumn;
use function ON\Data\ORM\Support\collectionFieldRef;
use function ON\Data\ORM\Support\collectionPrimaryKey;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Record\Record;
use ON\Data\Record\ValueRef;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Database\Query\Expr;
use ON\Database\Query\Expression\SubqueryExpr;
use RuntimeException;
use function sprintf;

/** Retorna a CollectionInterface dona da relação (parent). */
function relationOwnerCollection(RelationInterface $relation): CollectionInterface
{
	$parent = $relation->getParent();
	if (! $parent instanceof CollectionInterface) {
		throw new RuntimeException(sprintf("Relation '%s' has no parent CollectionInterface.", $relation->getName()));
	}

	return $parent;
}

/**
 * Emparelha nomes lógicos de campos em colunas físicas dirigidas (leftCol => rightCol).
 *
 * @param list<string> $leftFields
 * @param list<string> $rightFields
 * @return array<string, string>
 */
function zipRelationColumns(
	CollectionInterface $leftDef,
	array $leftFields,
	CollectionInterface $rightDef,
	array $rightFields,
): array {
	$map = [];
	foreach ($leftFields as $i => $lField) {
		$rField = $rightFields[$i] ?? $lField;
		$lCol = collectionFieldColumn($leftDef, $lField);
		$rCol = collectionFieldColumn($rightDef, $rField);
		$map[$lCol] = $rCol;
	}

	return $map;
}

/**
 * Pure ORM-side helper: maps a directed field map (dstCol => srcCol) to confirmed values or ValueRefs.
 *
 * @param array<string, string> $dstToSrc
 * @return array<string, mixed>
 */
function mapRefs(Record $source, array $dstToSrc): array
{
	return array_map(
		static function (string $srcCol) use ($source): mixed {
			$field = $source->collection->getFieldNameByColumn($srcCol);

			return $source->has($field) ? $source->get($field) : $source->ref($field);
		},
		$dstToSrc,
	);
}

/**
 * @param array<string, string> $dstToSrc
 * @return array<string, string> Destination column => input name in the pending update.
 */
function pendingJoinInputs(?Command $command, array $dstToSrc): array
{
	if ($command === null || $command->kind !== ChangeOperation::Update) {
		return [];
	}

	$inputs = [];
	foreach ($dstToSrc as $destination => $source) {
		$field = $command->collection()->getFieldNameByColumn($source);
		if ($command->values->has($source)) {
			$inputs[$destination] = $source;
		} elseif ($command->values->has($field)) {
			$inputs[$destination] = $field;
		}
	}

	return $inputs;
}

/**
 * Pure scalar tuple helper for Loaders (Query layer — zero ORM dependency).
 *
 * @template TRow
 * @param TRow $row
 * @param list<string> $columns
 * @param RowIndexInterface<TRow> $index
 * @return list<int|string>|null
 */
function readScalarTuple(mixed $row, array $columns, RowIndexInterface $index): ?array
{
	$vals = $index->read($row, $columns);
	if ($vals === null) {
		return null;
	}

	$tuple = [];
	foreach ($vals as $v) {
		if (! is_int($v) && ! is_string($v)) {
			return null;
		}
		$tuple[] = $v;
	}

	return $tuple;
}

/**
 * Mapa dirigido de colunas físicas de FK (childFkCol => parentReferencedCol) a partir da RelationInterface real do master.
 *
 * @return array<string, string>
 */
function foreignKeyColumnMap(RelationInterface $relation, bool $onOwner): array
{
	$owner = relationOwnerCollection($relation);
	$target = $relation->getCollection();

	if ($onOwner) {
		return zipRelationColumns($owner, $relation->getInnerKeys(), $target, $relation->getOuterKeys());
	}

	return zipRelationColumns($target, $relation->getOuterKeys(), $owner, $relation->getInnerKeys());
}

/**
 * @template TRow
 * @param TRow $owner
 * @param RowIndexInterface<TRow> $index
 * @return array{members: list<TRow>, coverage: RelationLoadKnowledge}
 */
function navigateInverseForeignKey(RelationInterface $relation, mixed $owner, RowIndexInterface $index): array
{
	$fk = foreignKeyColumnMap($relation, onOwner: false);
	$tuple = readScalarTuple($owner, array_values($fk), $index);
	if ($tuple === null) {
		return ['members' => [], 'coverage' => RelationLoadKnowledge::Unknown];
	}

	$columns = array_keys($fk);
	$target = $relation->getCollection();
	$members = $index->findBy($target, $columns, $tuple);
	if ($relation->getCardinality() === RelationCardinality::SINGLE && count($members) > 1) {
		throw new RuntimeException("Singular relation '{$relation->getName()}' has more than one target.");
	}

	return ['members' => $members, 'coverage' => $index->coverage($target, $columns, $tuple)];
}

/**
 * @param array<string, string> $foreignKey childFkCol => parentReferencedCol
 * @return array<string, mixed>
 */
function inverseOwnerForeignKeyValues(
	RelationInterface $relation,
	Record $owner,
	array $foreignKey,
	Attempt $attempt,
	bool $allowUnpersisted,
): array {
	$values = mapRefs($owner, $foreignKey);
	foreach ($values as $column => $value) {
		$name = $owner->collection->getName() . '.' . $relation->getName();
		if ($value === null) {
			throw new RuntimeException("Relation '{$name}' cannot guard ownership with null owner key for '{$column}'.");
		}
		if (! $allowUnpersisted && $value instanceof ValueRef && $attempt->primaryCommandFor($owner)?->kind !== ChangeOperation::Create) {
			throw new RuntimeException("Relation '{$name}' cannot verify ownership without a confirmed owner key for '{$column}'.");
		}
	}

	return $values;
}

/** @param array<string, string> $foreignKey childFkCol => parentReferencedCol */
function planInverseForeignKeyUnlink(
	RelationInterface $relation,
	Record $owner,
	Record $child,
	array $foreignKey,
	RelationLink|RelationReplace $realized,
	Attempt $attempt,
	?ExpectedAffectedRows $expectedRows = null,
): Command {
	$exclusive = $relation->isExclusive();
	if (! $exclusive && ! $relation->isNullable()) {
		$name = $owner->collection->getName() . '.' . $relation->getName();

		throw new RuntimeException("Relation '{$name}' cannot unlink target by nulling foreign key because the relation is not nullable.");
	}

	$conditions = [];
	if ($owner->hasKey() && array_diff(array_values($foreignKey), collectionPrimaryKey($owner->collection)) !== []) {
		// Read the current owner by identity. The limited derived source supports self-table writes.
		$source = $attempt->ownershipSource($owner, array_values($foreignKey));
		foreach ($foreignKey as $childColumn => $ownerColumn) {
			$value = $source->asSource('relation_owner')->select(Expr::column($ownerColumn, 'relation_owner'));
			$conditions[] = collectionFieldRef($child->collection, $childColumn)->eq(new SubqueryExpr($value));
		}
	} else {
		$values = inverseOwnerForeignKeyValues($relation, $owner, $foreignKey, $attempt, allowUnpersisted: false);
		foreach ($values as $column => $value) {
			$conditions[] = collectionFieldRef($child->collection, $column)->eq($value);
		}
	}

	$command = Command::derived(
		$exclusive ? ChangeOperation::Delete : ChangeOperation::Update,
		$child,
		ChangeSet::relational($owner, Origin::User),
		ownerConditions: $conditions,
		expectedRows: $expectedRows ?? ExpectedAffectedRows::zeroOrOne(),
	)->realizes($realized);
	if (! $exclusive) {
		$command->values->set(array_fill_keys(array_keys($foreignKey), null), origin: Origin::Inferred);
	}
	$ownerUpdate = $attempt->primaryCommandFor($owner);
	if ($ownerUpdate !== null && ! $ownerUpdate->isFrozen() && pendingJoinInputs($ownerUpdate, $foreignKey) !== []) {
		$ownerUpdate->after($command);
	}
	$attempt->addUnlinkCommand($command, $owner, $relation->getName(), $child);

	return $command;
}

/**
 * Shared stateless FK write helper (contributes to primary Command when one exists for $child,
 * or creates a dedicated UPDATE Command).
 *
 * @param array<string, string> $foreignKey childFkCol => parentReferencedCol
 */
function planForeignKey(
	string $action,
	array $foreignKey,
	Record $parent,
	Record $child,
	Attempt $attempt,
	?string $ownerRelation = null,
	RelationLink|RelationReplace|null $realized = null,
	?Record $unlinkOwner = null,
	?Record $unlinkTarget = null,
): Command {
	if ($action === 'link') {
		$existing = $attempt->primaryCommandFor($child);
		$parentCommand = $attempt->primaryCommandFor($parent);
		$values = mapRefs($parent, $foreignKey);
		$pending = pendingJoinInputs($parentCommand, $foreignKey);
		$orderedReplace = $realized instanceof RelationReplace && $realized->submissionPhase !== null;
		$merge = $existing !== null
			&& ! $existing->isFrozen()
			&& $existing->kind !== ChangeOperation::Delete
			&& (! $orderedReplace || $attempt->canMergeReplacementIntoCreate($existing))
			&& ! $existing->conditions()->hasTag('relation.guard')
			&& ! $existing->conditions()->hasTag(ConditionTag::CORRELATION);

		foreach ($pending as $column => $input) {
			// A merged self-link must use the same assignment as the referenced column.
			$values[$column] = $merge && $parentCommand === $existing
				? $parentCommand->values->get($input)
				: $parent->ref($parent->collection->getFieldNameByColumn($foreignKey[$column]));
		}

		if ($merge) {
			foreach ($values as $col => $val) {
				$field = $child->collection->getFieldNameByColumn($col);
				foreach (array_unique([$field, $col]) as $input) {
					// A new DTO may hold a null placeholder until the parent key is generated.
					if ($existing->values->originOf($input) === Origin::User
						&& ($existing->kind !== ChangeOperation::Create || $existing->values->get($input) !== null)) {
						$existing->requireSame($col, $existing->values->get($input));
					}
				}
				$existing->values->set($col, $val, Origin::Inferred);
			}
			if ($realized !== null) {
				$existing->realizes($realized);
			}
			if ($parentCommand !== null && $pending !== [] && $existing !== $parentCommand) {
				$existing->after($parentCommand);
			}

			return $existing;
		}
		$cmd = Command::fromChangeSet(ChangeSet::update($child)->set($values));
		if ($parentCommand !== null && $pending !== []) {
			$cmd->after($parentCommand);
		}
		if ($realized !== null) {
			$cmd->realizes($realized);
		}
		$attempt->addCommand($cmd);

		return $cmd;
	}

	if ($action === 'unlink') {
		$parentRefs = mapRefs($parent, $foreignKey);
		foreach ($parentRefs as $col => $val) {
			if ($val === null) {
				throw new RuntimeException("Cannot unlink '{$child->collection->getName()}.{$col}' with null parent key.");
			}
		}
		$cs = ChangeSet::update($child)
			->set(array_fill_keys(array_keys($foreignKey), null))
			->expect(ExpectedAffectedRows::zeroOrOne());
		foreach ($parentRefs as $col => $val) {
			$cs->where(collectionFieldRef($child->collection, $col)->eq($val), 'relation.guard');
		}
		$command = Command::fromChangeSet($cs);
		if ($realized !== null) {
			$command->realizes($realized);
		}
		$parentUpdate = $attempt->primaryCommandFor($parent);
		if ($parentUpdate !== null && ! $parentUpdate->isFrozen() && pendingJoinInputs($parentUpdate, $foreignKey) !== []) {
			$parentUpdate->after($command);
		}
		if ($ownerRelation !== null) {
			$attempt->addUnlinkCommand($command, $unlinkOwner ?? $parent, $ownerRelation, $unlinkTarget ?? $child);
		} else {
			$attempt->addCommand($command);
		}

		return $command;
	}

	throw new RuntimeException("Unsupported FK action '{$action}'.");
}

/**
 * Resolve os mapas físicos de colunas de uma relação com tabela intermediária:
 *   through: CollectionInterface da tabela intermediária
 *   ownerKey:  pivotCol => ownerReferencedCol
 *   targetKey: pivotCol => targetReferencedCol
 *
 * @return array{through: CollectionInterface, ownerKey: array<string, string>, targetKey: array<string, string>}
 */
function m2mColumnMaps(RelationSchema $toPivot, RelationSchema $toTarget): array
{
	return [
		'through' => $toPivot->target,
		'ownerKey' => zipRelationColumns(
			$toPivot->target,
			$toPivot->keys->getRightFields(),
			$toPivot->source,
			$toPivot->keys->getLeftFields(),
		),
		'targetKey' => zipRelationColumns(
			$toTarget->source,
			$toTarget->keys->getLeftFields(),
			$toTarget->target,
			$toTarget->keys->getRightFields(),
		),
	];
}
