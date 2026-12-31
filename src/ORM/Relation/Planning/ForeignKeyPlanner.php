<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Planning;

use function array_fill_keys;
use function array_keys;
use function array_values;
use function count;
use ON\Data\Definition\Relation\ReferenceSide;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Planning\ExpectedAffectedRows;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\FieldRef;
use ON\Data\ORM\Write\Origin;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Record\Record;
use ON\Data\Record\ValueRef;
use ON\Database\Query\Expr;
use ON\Database\Query\Expression\SubqueryExpr;
use RuntimeException;
use function sprintf;

/** Plans assignments and ownership guards for one directed foreign key. */
final readonly class ForeignKeyPlanner
{
	/** @var array<string, string> Child field to parent field. */
	public array $fields;

	private bool $onOwner;

	public function __construct(
		private RelationInterface $relation,
		private Planning $planning,
	) {
		$path = $relation->getRelationPath();
		$link = count($path->steps) === 1 ? $path->fixedStep() : null;
		if ($link === null) {
			throw new RuntimeException(sprintf("Relation '%s' does not define a direct foreign key.", $relation->getName()));
		}
		$this->onOwner = $link->referenceSide === ReferenceSide::SOURCE;
		$this->fields = ($this->onOwner ? $link->keys : $link->keys->reverse())->getMap();
	}

	/** @return array<string, scalar|null|ValueRef> */
	public function ownerValues(Record $owner, bool $allowUnpersisted = false): array
	{
		$values = $owner->references($this->fields);
		foreach ($values as $column => $value) {
			$name = $owner->collection->getName() . '.' . $this->relation->getName();
			if ($value === null) {
				throw new RuntimeException("Relation '{$name}' cannot guard ownership with null owner key for '{$column}'.");
			}
			if (! $allowUnpersisted && $value instanceof ValueRef && $this->planning->primaryCommandFor($owner)?->kind !== ChangeOperation::Create) {
				throw new RuntimeException("Relation '{$name}' cannot verify ownership without a confirmed owner key for '{$column}'.");
			}
		}

		return $values;
	}

	public function unlink(Record $owner, Record $child, ?ExpectedAffectedRows $expectedRows = null): Command
	{
		if ($this->onOwner) {
			return $this->clear($owner, $child);
		}
		$exclusive = $this->relation->isExclusive();
		if (! $exclusive && ! $this->relation->isNullable()) {
			$name = $owner->collection->getName() . '.' . $this->relation->getName();

			throw new RuntimeException("Relation '{$name}' cannot unlink target by nulling foreign key because the relation is not nullable.");
		}

		$conditions = [];
		if ($owner->hasKey() && array_diff(array_values($this->fields), $owner->collection->getPrimaryKey()) !== []) {
			// Read the current owner by identity. The limited derived source supports self-table writes.
			$source = $this->planning->ownershipSource($owner, array_values($this->fields));
			foreach ($this->fields as $childColumn => $ownerColumn) {
				$value = $source->asSource('relation_owner')->select(Expr::column($ownerColumn, 'relation_owner'));
				$conditions[] = FieldRef::forCollection($child->collection, $childColumn)->eq(new SubqueryExpr($value));
			}
		} else {
			$values = $this->ownerValues($owner);
			foreach ($values as $column => $value) {
				$conditions[] = FieldRef::forCollection($child->collection, $column)->eq($value);
			}
		}

		$command = Command::derived(
			$exclusive ? ChangeOperation::Delete : ChangeOperation::Update,
			$child,
			ChangeSet::relational($owner, Origin::User),
			ownerConditions: $conditions,
			expectedRows: $expectedRows ?? ExpectedAffectedRows::zeroOrOne(),
		);
		if (! $exclusive) {
			$command->values->set(array_fill_keys(array_keys($this->fields), null), origin: Origin::Inferred);
		}
		$ownerUpdate = $this->planning->primaryCommandFor($owner);
		if ($ownerUpdate !== null && ! $ownerUpdate->isFrozen() && $ownerUpdate->getUpdatedInputs($this->fields) !== []) {
			$ownerUpdate->after($command);
		}
		$this->planning->unlink($command, $owner, $this->relation->getName(), $child);

		return $command;
	}

	public function link(Record $parent, Record $child): Command
	{
		$existing = $this->planning->primaryCommandFor($child);
		$parentCommand = $this->planning->primaryCommandFor($parent);
		$values = $parent->references($this->fields);
		$pending = ($parentCommand?->getUpdatedInputs($this->fields) ?? []);
		$merge = $existing !== null
			&& ! $existing->isFrozen()
			&& $existing->kind !== ChangeOperation::Delete
			&& $this->planning->canMerge($existing)
			&& ! $existing->getConditions()->hasTag('relation.guard')
			&& ! $existing->getConditions()->hasTag(ConditionTag::CORRELATION);

		foreach ($pending as $column => $input) {
			$values[$column] = $parent->ref($input);
		}

		if ($merge) {
			$this->planning->assign($existing, $values);
			if ($parentCommand !== null && $pending !== [] && $existing !== $parentCommand) {
				$existing->after($parentCommand);
			}

			return $existing;
		}
		$cmd = Command::fromChangeSet(ChangeSet::update($child)->set($values));
		if ($parentCommand !== null && $pending !== []) {
			$cmd->after($parentCommand);
		}
		$this->planning->addCommand($cmd);

		return $cmd;
	}

	private function clear(Record $parent, Record $child): Command
	{
		$parentRefs = $parent->references($this->fields);
		foreach ($parentRefs as $col => $val) {
			if ($val === null) {
				throw new RuntimeException("Cannot unlink '{$child->collection->getName()}.{$col}' with null parent key.");
			}
		}
		$cs = ChangeSet::update($child)
			->set(array_fill_keys(array_keys($this->fields), null))
			->expect(ExpectedAffectedRows::zeroOrOne());
		foreach ($parentRefs as $col => $val) {
			$cs->where(FieldRef::forCollection($child->collection, $col)->eq($val), 'relation.guard');
		}
		$command = Command::fromChangeSet($cs);
		$parentUpdate = $this->planning->primaryCommandFor($parent);
		if ($parentUpdate !== null && ! $parentUpdate->isFrozen() && $parentUpdate->getUpdatedInputs($this->fields) !== []) {
			$parentUpdate->after($command);
		}
		$this->planning->unlink($command, $child, $this->relation->getName(), $parent);

		return $command;
	}
}
