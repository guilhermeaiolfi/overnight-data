<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql;

use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Database\Sql\Dialect\DialectInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\RuntimeDefinition;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\Internal\ConditionalRowCommand;
use ON\Data\ORM\Persistence\UpdateCommand;

/** @internal */
final readonly class SqlCommandCompiler
{
	public function __construct(
		private DialectInterface $dialect,
		private string $tablePrefix,
		private ?SqlExpressionCompiler $expressionCompiler = null,
	) {
	}

	/** @param list<FieldInterface> $returning */
	public function insert(InsertCommand $command, array $returning): SqlFragment
	{
		$collection = $command->getCollection();
		RuntimeDefinition::assertBuilt($collection, 'SqlCommandCompiler::insert()');
		$this->assertCollectionFields($collection, $returning, 'SqlCommandCompiler::insert()');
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
		$where = $this->mutationWhere($command);

		return new SqlFragment(
			'UPDATE ' . $this->table($collection) . ' SET ' . implode(', ', $assignments) . ' WHERE ' . $where->sql(),
			[...array_values($changes), ...$where->parameters()],
		);
	}

	public function delete(DeleteCommand $command): SqlFragment
	{
		$collection = $command->getCollection();
		$where = $this->mutationWhere($command);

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
		RuntimeDefinition::assertBuilt($collection, 'SqlCommandCompiler::selectReadback()');
		$this->assertCollectionFields($collection, $fields, 'SqlCommandCompiler::selectReadback()');
		$where = $this->identity($collection, $identity);
		$limit = $this->dialect->compileLimitOffset(1, null, false);

		return new SqlFragment(
			'SELECT ' . implode(', ', $this->quoteColumns($fields))
				. ' FROM ' . $this->table($collection) . ' WHERE ' . $where->sql() . ' ' . $limit->sql(),
			[...$where->parameters(), ...$limit->parameters()],
		);
	}

	private function mutationWhere(ConditionalRowCommand $command): SqlFragment
	{
		$collection = $command->getCollection();
		$conditions = [$this->identity($collection, $command->getIdentity())];
		$extra = $command->getConditions();

		if ($extra !== []) {
			$compiler = $this->expressionCompiler();
			$table = $this->table($collection);

			foreach ($extra as $condition) {
				try {
					$conditions[] = $compiler->compileCondition(
						$condition,
						$command->getFieldSource(),
						$table,
					);
				} catch (UnsupportedQueryException $exception) {
					throw new InvalidCommandException($exception->getMessage(), 0, $exception);
				}
			}
		}

		return SqlFragment::join(' AND ', $conditions);
	}

	private function expressionCompiler(): SqlExpressionCompiler
	{
		return $this->expressionCompiler ?? new SqlExpressionCompiler(
			$this->dialect,
			ConversionGateway::createDefault(),
		);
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

	/**
	 * @param list<FieldInterface> $fields
	 */
	private function assertCollectionFields(CollectionInterface $collection, array $fields, string $context): void
	{
		foreach ($fields as $field) {
			if ($field->getParent() === $collection) {
				continue;
			}

			if (! $field->getParent()->isBuilt()) {
				RuntimeDefinition::assertBuilt($field->getParent(), $context);
			}

			throw new InvalidCommandException(sprintf(
				"%s received field '%s' from '%s', expected collection '%s'.",
				$context,
				$field->getName(),
				$field->getParent()->getName(),
				$collection->getName(),
			));
		}
	}
}
