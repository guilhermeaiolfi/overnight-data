<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql;

use ON\Data\Database\Sql\Dialect\DialectInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\FieldMatchPrecondition;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\RelatedRowPrecondition;
use ON\Data\ORM\Persistence\RowPreconditionInterface;
use ON\Data\ORM\Persistence\UpdateCommand;

/** @internal */
final readonly class SqlCommandCompiler
{
	public function __construct(private DialectInterface $dialect, private string $tablePrefix)
	{
	}

	/** @param list<FieldInterface> $returning */
	public function insert(InsertCommand $command, array $returning): SqlFragment
	{
		$collection = $command->getCollection();
		$values = $this->mapFieldValuesToColumns($collection, $command->getValues());
		$sql = $this->dialect->compileInsert(
			$this->table($collection),
			array_keys($values),
			array_fill(0, count($values), '?'),
			$this->quoteColumns($returning),
		);

		return new SqlFragment($sql, array_values($values));
	}

	public function update(UpdateCommand $command): SqlFragment
	{
		$collection = $command->getCollection();
		$changes = $this->mapFieldValuesToColumns($collection, $command->getChanges());
		if ($changes === []) {
			throw new InvalidCommandException('Update command changes cannot be empty.');
		}

		$assignments = array_map(static fn (string $column): string => $column . ' = ?', array_keys($changes));
		$where = $this->mutationWhere($collection, $command->getIdentity(), $command->getPreconditions());

		return new SqlFragment(
			'UPDATE ' . $this->table($collection) . ' SET ' . implode(', ', $assignments) . ' WHERE ' . $where->sql(),
			[...array_values($changes), ...$where->parameters()],
		);
	}

	public function delete(DeleteCommand $command): SqlFragment
	{
		$collection = $command->getCollection();
		$where = $this->mutationWhere($collection, $command->getIdentity(), $command->getPreconditions());

		return new SqlFragment(
			'DELETE FROM ' . $this->table($collection) . ' WHERE ' . $where->sql(),
			$where->parameters(),
		);
	}

	/**
	 * @param non-empty-list<FieldInterface> $fields
	 * @param array<string, mixed> $identity
	 */
	public function selectReadback(CollectionInterface $collection, array $fields, array $identity): SqlFragment
	{
		$where = $this->identity($collection, $identity);
		$limit = $this->dialect->compileLimitOffset(1, null, false);

		return new SqlFragment(
			'SELECT ' . implode(', ', $this->quoteColumns($fields))
				. ' FROM ' . $this->table($collection) . ' WHERE ' . $where->sql() . ' ' . $limit->sql(),
			[...$where->parameters(), ...$limit->parameters()],
		);
	}

	/**
	 * @param array<string, mixed> $identity
	 * @param list<RowPreconditionInterface> $preconditions
	 */
	private function mutationWhere(CollectionInterface $collection, array $identity, array $preconditions): SqlFragment
	{
		$conditions = [$this->identity($collection, $identity)];
		foreach ($preconditions as $precondition) {
			$conditions[] = $this->compilePrecondition($collection, $precondition);
		}

		return SqlFragment::join(' AND ', $conditions);
	}

	private function compilePrecondition(CollectionInterface $target, RowPreconditionInterface $precondition): SqlFragment
	{
		if ($precondition instanceof FieldMatchPrecondition) {
			return $this->identity($target, $precondition->fields);
		}

		if ($precondition instanceof RelatedRowPrecondition) {
			return $this->relatedRowMatch($target, $precondition);
		}

		throw new InvalidCommandException(sprintf(
			"Unsupported SQL row precondition '%s'.",
			$precondition::class,
		));
	}

	private function relatedRowMatch(CollectionInterface $target, RelatedRowPrecondition $precondition): SqlFragment
	{
		$targetTable = $this->table($target);
		$alias = $this->dialect->quoteIdentifier('precondition_row');
		if (strcasecmp($alias, $targetTable) === 0) {
			$alias = $this->dialect->quoteIdentifier('matched_precondition_row');
		}

		$refColumns = [];
		$joins = [];
		foreach ($precondition->keys->getPairs() as $pair) {
			$refColumn = $this->dialect->quoteIdentifier($this->requireField($precondition->collection, $pair['left'])->getColumn());
			$targetColumn = $this->dialect->quoteIdentifier($this->requireField($target, $pair['right'])->getColumn());
			$refColumns[] = $refColumn;
			$joins[] = $targetTable . '.' . $targetColumn . ' = ' . $alias . '.' . $refColumn;
		}
		$refColumns = array_values(array_unique($refColumns));

		$identity = $this->identity($precondition->collection, $precondition->identity);
		// The bounded derived table prevents MySQL from merging a self-relation lookup into the write.
		$limit = $this->dialect->compileLimitOffset(1, null, false);
		$refRow = 'SELECT ' . implode(', ', $refColumns) . ' FROM ' . $this->table($precondition->collection)
			. ' WHERE ' . $identity->sql() . ' ' . $limit->sql();

		return new SqlFragment(
			'EXISTS (SELECT 1 FROM (' . $refRow . ') AS ' . $alias . ' WHERE ' . implode(' AND ', $joins) . ')',
			[...$identity->parameters(), ...$limit->parameters()],
		);
	}

	private function requireField(CollectionInterface $collection, string $fieldName): FieldInterface
	{
		$field = $collection->getField($fieldName);
		if ($field === null) {
			throw new InvalidCommandException(sprintf(
				"Persistence command for collection '%s' contains unknown field '%s'.",
				$collection->getName(),
				$fieldName,
			));
		}

		return $field;
	}

	/** @param array<string, mixed> $identity */
	private function identity(CollectionInterface $collection, array $identity): SqlFragment
	{
		if ($identity === []) {
			throw new InvalidCommandException('Persistence command identity cannot be empty.');
		}

		$conditions = [];
		$params = [];
		foreach ($this->mapFieldValuesToColumns($collection, $identity) as $column => $value) {
			if ($value === null) {
				$conditions[] = $column . ' IS NULL';
			} else {
				$conditions[] = $column . ' = ?';
				$params[] = $value;
			}
		}

		return SqlFragment::withParameters(implode(' AND ', $conditions), $params);
	}

	private function table(CollectionInterface $collection): string
	{
		$table = $collection->getTable();

		return $this->dialect->quoteTable($table !== '' ? $table : $collection->getName(), $this->tablePrefix);
	}

	/**
	 * @param list<FieldInterface> $fields
	 * @return list<string>
	 */
	private function quoteColumns(array $fields): array
	{
		return array_map(
			fn (FieldInterface $field): string => $this->dialect->quoteIdentifier($field->getColumn()),
			$fields,
		);
	}

	/**
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	private function mapFieldValuesToColumns(CollectionInterface $collection, array $values): array
	{
		$mapped = [];
		foreach ($values as $fieldName => $value) {
			$field = $collection->getField((string) $fieldName);
			if ($field === null) {
				throw new InvalidCommandException(sprintf(
					"Persistence command for collection '%s' contains unknown field '%s'.",
					$collection->getName(),
					$fieldName,
				));
			}

			$mapped[$this->dialect->quoteIdentifier($field->getColumn())] = $value;
		}

		return $mapped;
	}
}
