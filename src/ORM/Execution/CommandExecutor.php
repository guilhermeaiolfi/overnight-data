<?php

declare(strict_types=1);

namespace ON\Data\ORM\Execution;

use function array_diff;
use function array_diff_key;
use function array_fill_keys;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_replace;
use DateTimeInterface;
use function in_array;
use InvalidArgumentException;
use function is_int;
use function is_string;
use LogicException;
use ON\Data\Database\WriteReadback;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Key;
use ON\Data\Mapper\Field\BigIntFieldType;
use ON\Data\Mapper\Field\IntFieldType;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeKind;
use ON\Data\ORM\Behavior\FieldGenerators;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\BeforeExecution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\DeleteHook;
use ON\Data\ORM\Hook\HookRegistry;
use ON\Data\ORM\Persistence\SessionAccess;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Planning\NestedCreation;
use function ON\Data\ORM\Support\collectionFieldColumn;
use function ON\Data\ORM\Support\collectionPrimaryKey;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\FieldRef;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Record\Record;
use ON\Data\Record\ValueRef;
use ON\Database\Database;
use ON\Database\Exception\ReadbackConditionException;
use ON\Database\Query\Condition\ComparisonCondition;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Condition\ConditionItem;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Condition\LogicalCondition;
use ON\Database\Query\Condition\NotCondition;
use ON\Database\Query\Expr;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Expression\LiteralExpr;
use ON\Database\Query\Expression\ValueExpressionInterface;
use ON\Database\Query\ExprRewriter;
use ON\Database\Query\Write\PersistenceCommand;
use ON\Database\Query\Write\WriteIdentity;
use ON\Database\Schema\SchemaNaming;
use RuntimeException;
use function sprintf;
use function strtolower;

/** @internal Resolves and executes a physical write and records its provisional outcome. */
final class CommandExecutor
{
	public function __construct(
		private readonly Database $database,
		private readonly Attempt $attempt,
		private readonly RecordPublication $publication,
		private readonly ?SessionAccess $access,
		private readonly StorageValues $storage,
	) {
	}

	public function execute(
		Command $cmd,
		?HookRegistry $hooks,
		?FieldGenerators $generators,
	): Outcome {
		$col = $cmd->collection();
		$record = $cmd->record();
		$authorizedFields = [];
		$scope = null;
		$creation = $this->attempt->nestedCreationFor($cmd);
		if ($this->access !== null && $creation === null) {
			$authorizedFields = $this->resolveValues($cmd->authorizedValues());
			$identity = $record !== null ? $this->attempt->provisionalKey($record)?->getValues() : null;
			$scope = $this->access->forCommand($cmd, $authorizedFields, $identity);
		}

		$conditions = null;
		$guarded = false;
		$keyedIdentity = null;
		$postConditions = null;
		$postScope = null;
		if ($cmd->kind !== ChangeOperation::Create) {
			$conditions = new ConditionList();
			if ($record !== null) {
				$identity = $this->publication->identityWhere($record);
				if ($cmd->kind === ChangeOperation::Update
					&& ($cmd->logicalOperation === ChangeOperation::Update || ($scope !== null && $scope->activeForRoot($col) !== []))
				) {
					$keyedIdentity = $identity;
				} else {
					$this->addIdentityConditions($conditions, $this->storage->encode($col, $identity));
				}
			}
			$this->appendResolvedConditions($conditions, $cmd);
			$this->access?->guard($col, $scope, $conditions);
			if ($cmd->kind === ChangeOperation::Update && $scope !== null) {
				$postScope = $cmd->permission !== null || $cmd->kind !== $cmd->logicalOperation
					? $this->access->forCommand($cmd, $authorizedFields, $keyedIdentity, checkingWriteResult: true)
					: $scope;
				if ($keyedIdentity !== null) {
					$postConditions = new ConditionList();
					$guarded = $this->access->guard($col, $postScope, $postConditions);
				} else {
					$guarded = $postScope->activeForRoot($col) !== [];
				}
			}
		}
		$before = $hooks?->handlersFor(CommandHook::BeforeExecute, $col->getName());
		$verifyMatch = ! $cmd->expectedRows()->accepts(0)
			&& ($cmd->permission !== null || ($scope !== null && $this->access->hidesWriteTarget($col, $scope)));
		if ($before && $conditions !== null) {
			BeforeExecution::dispatch($before, $cmd, $this->attempt);
		}

		return match ($cmd->kind) {
			ChangeOperation::Create => $this->execCreate($cmd, $generators, $scope, $creation, $before ?? []),
			ChangeOperation::Update => $this->execUpdate($cmd, $generators, $conditions, $guarded, $postScope, $keyedIdentity, $guarded ? $postConditions : null, $verifyMatch),
			ChangeOperation::Delete => $this->execDelete($cmd, $conditions, $hooks?->deleteHooksFor($col->getName()) ?? [], $verifyMatch),
		};
	}

	private function execCreate(
		Command $cmd,
		?FieldGenerators $generators,
		?ScopeContext $scope,
		?NestedCreation $creation,
		array $before,
	): Outcome {
		$record = $cmd->record() ?? throw new RuntimeException('Create command requires a Record target.');
		$col = $record->collection;
		$table = $col->getTable();
		if ($creation === null && $before !== []) {
			BeforeExecution::dispatch($before, $cmd, $this->attempt);
		}
		$resolved = $this->resolveValues($cmd->values->all());
		$resolved = $generators?->finish($cmd, $this->attempt, $resolved) ?? $resolved;
		$this->assertAgreements($col, $resolved, $cmd->agreements());
		$access = $this->access;
		$nested = null;
		if ($creation !== null && $access !== null) {
			$original = $this->resolveValues($creation->values);
			$captured = $this->resolveValues($cmd->authorizedValues()) + $original;
			$submitted = array_replace($captured, $original);
			$final = array_replace($captured, array_intersect_key($resolved, $captured));
			$payloads = [$submitted];
			foreach ([$captured, $final] as $payload) {
				if (! in_array($payload, $payloads, true)) {
					$payloads[] = $payload;
				}
			}
			$nested = $access->forNestedCreate($cmd, $creation, $this->attempt, $payloads, $resolved);
			if ($before !== []) {
				BeforeExecution::dispatch($before, $cmd, $this->attempt);
			}
		}

		$pkCols = collectionPrimaryKey($col);
		$singlePk = \count($pkCols) === 1 ? $pkCols[0] : null;
		$missingPk = $singlePk !== null && ! isset($resolved[$singlePk]) ? $singlePk : null;

		$returning = $cmd->returning->all();
		$expected = [];
		foreach ($generators?->databaseFields() ?? [] as $column) {
			if (! isset($resolved[$column])) {
				unset($resolved[$column]);
				$expected[] = $column;
			}
		}
		$autoIncrement = false;
		$sequence = null;
		if ($missingPk !== null) {
			if (! in_array($missingPk, $expected, true)) {
				$expected[] = $missingPk;
			}
			$field = $col->getPrimaryKeyFields()[0];
			$generated = $field->isGeneratedWhen(When::INSERT);
			$sequence = $generated ? $field->getGeneratorSequence() : null;
			$storageType = $field->getDataType();
			$integerIdentity = $storageType instanceof StorageType
				? in_array($storageType->kind, [StorageTypeKind::INT, StorageTypeKind::BIGINT], true)
				: in_array(strtolower($storageType ?? $field->getType()), [...IntFieldType::getNames(), ...BigIntFieldType::getNames()], true);
			// A database generator can also describe a default or a trigger-generated value.
			$autoIncrement = $field->isAutoIncrement() && $generated && ! $field->hasDefault() && $integerIdentity;
		}
		$returning = in_array('*', $returning, true) ? ['*'] : array_values(array_unique([...$returning, ...$expected]));
		$returning = $this->storage->columns($col, $returning);
		$expected = $this->storage->columns($col, $expected);
		$missingPk = $missingPk === null ? null : collectionFieldColumn($col, $missingPk);
		$storedValues = $this->storage->encode($col, $resolved);
		$dbCmd = $resolved === [] && ! $cmd->ignoresIfExists()
			? PersistenceCommand::insertDefaults($table, returning: $returning, generatedIdColumn: $missingPk)
			: PersistenceCommand::insert(
				table: $table,
				values: $storedValues,
				returning: $returning,
				conflictColumns: $cmd->ignoresIfExists() ? [] : null,
				generatedIdColumn: $missingPk,
			);

		$writeResult = $this->database->executeInsert($dbCmd, $col->getUniqueKeyColumns(), $autoIncrement, $sequence);
		$affected = $writeResult->affectedRows;

		$returnedRow = $writeResult->firstRow() ?? [];
		$ignoredExisting = $cmd->ignoresIfExists() && $affected === 0;
		if ($ignoredExisting) {
			// An ignored INSERT returns no row. Recover the authoritative existing row by declared unique key.
			$fetched = $this->publication->findExistingByUniqueKey($col, array_replace($storedValues, $returnedRow));
			if ($fetched === null) {
				throw new RuntimeException("Ignored INSERT on '{$col->getName()}' could not recover the existing row by any declared unique key.");
			}
			$returnedRow = array_replace($returnedRow, $fetched);
		} elseif ($missingPk !== null && ! isset($returnedRow[$missingPk]) && $affected > 0 && $writeResult->generatedId !== null) {
			$returnedRow[$missingPk] = $writeResult->generatedId;
		}

		if ($affected > 0 && array_diff($expected, array_keys($returnedRow)) !== []) {
			throw new RuntimeException("Database-generated INSERT on '{$col->getName()}' requires RETURNING or a stable unique key.");
		}

		if ($scope !== null) {
			$access?->verifyRows($col, $scope, [$ignoredExisting ? $returnedRow : array_replace($storedValues, $returnedRow)]);
		}

		$decoded = $this->storage->decode($col, $returnedRow);
		if ($ignoredExisting) {
			foreach ($pkCols as $pkCol) {
				if (array_key_exists($pkCol, $resolved) && $resolved[$pkCol] !== null
					&& (! array_key_exists($pkCol, $decoded) || $decoded[$pkCol] !== $resolved[$pkCol])) {
					throw new RuntimeException(
						"Identity collision on '{$col->getName()}': ignored INSERT primary key '{$pkCol}' disagrees with recovered row.",
					);
				}
			}
			$resolved = $decoded;
		} else {
			$resolved = array_replace($resolved, $decoded);
		}
		if ($nested !== null && $access !== null) {
			$identity = array_intersect_key($resolved, array_fill_keys($pkCols, true));
			if ($affected !== 1 || $pkCols === [] || count($identity) !== count($pkCols) || in_array(null, $identity, true)) {
				$access->deny();
			}
			foreach (array_intersect_key($identity, $nested['keys']) as $column => $value) {
				if ($nested['keys'][$column] !== $value) {
					$access->deny();
				}
			}
			foreach ($nested['scopes'] as $nestedScope) {
				$access->verifyNestedRow($col, $nestedScope, $identity + $nested['keys']);
			}
		}
		$generatedKey = null;
		if ($missingPk !== null && $affected > 0) {
			$pkVal = $resolved[$singlePk] ?? null;
			if (! is_int($pkVal) && ! is_string($pkVal)) {
				throw new RuntimeException("Database-generated INSERT on '{$col->getName()}' did not produce a valid primary key.");
			}
			$generatedKey = $col->getKey($pkVal);
		}

		$outcome = new Outcome(
			$cmd,
			affectedRows: $affected,
			matchedRows: $cmd->ignoresIfExists() ? 1 : $affected,
			generatedKey: $generatedKey,
			rows: $resolved === [] ? [] : [$resolved],
		);
		$this->attempt->recordOutcome($outcome, $resolved);

		return $outcome;
	}

	/** @param ?array<string, mixed> $updateIdentity */
	private function execUpdate(
		Command $cmd,
		?FieldGenerators $generators,
		ConditionList $dbConditions,
		bool $guarded,
		?ScopeContext $scope = null,
		?array $updateIdentity = null,
		?ConditionList $postConditions = null,
		bool $verifyMatch = false,
	): Outcome {
		$col = $cmd->collection();
		$resolvedValues = $this->resolveValues($cmd->values->all());
		$resolvedValues = $generators?->finish($cmd, $this->attempt, $resolvedValues) ?? $resolvedValues;
		$this->assertAgreements($col, $resolvedValues, $cmd->agreements());

		$record = $cmd->record();
		$identity = $updateIdentity ?? ($record !== null ? $this->attempt->provisionalKey($record)?->getValues() : null) ?? [];
		foreach ($identity as $pkCol => $pkVal) {
			if (array_key_exists($pkCol, $resolvedValues) && $resolvedValues[$pkCol] !== $pkVal) {
				throw new LogicException(sprintf(
					"Cannot modify primary key column '%s.%s' on an existing Record.",
					$col->getName(),
					$pkCol,
				));
			}
		}
		$generated = $generators?->databaseFields() ?? [];
		if ($generated !== []) {
			$resolvedValues = array_diff_key($resolvedValues, array_flip($generated), $identity);
			if ($resolvedValues === []) {
				throw new LogicException("UPDATE on '{$col->getName()}' has no values outside database-generated fields.");
			}
		}
		if ($record !== null && $updateIdentity !== null) {
			return $this->execIdentityUpdate($cmd, $record, $updateIdentity, $dbConditions, $postConditions, $resolvedValues, $generated, $verifyMatch);
		}
		$updatedFields = [...array_keys($resolvedValues), ...$generated];
		$returning = $cmd->returning->all();
		if ($guarded) {
			$returning = array_values(array_unique([...$returning, ...$col->getPrimaryKey()]));
		}
		$candidates = $record === null ? $this->publication->bulkCandidates($col, $dbConditions) : [];
		$readback = WriteReadback::forBulkUpdate($this->database);
		$lockAllMatches = $readback === WriteReadback::Locked && ($returning !== [] || $generated !== []);
		$readbackKey = $returning !== [] || $generated !== [] ? $this->publication->stableUpdateKey($col, $updatedFields) : [];
		if ($generated !== []) {
			$returning = array_values(array_unique([...$returning, ...$generated, ...$readbackKey]));
		}

		$unidentifiable = [];
		if (! $lockAllMatches && $candidates !== []) {
			[$candidates, $unidentifiable] = $this->publication->matchTrackedForBulkUpdate($col, $candidates, $dbConditions, $readback);
		}

		$readbackFields = $returning;
		if ($readbackKey !== [] && ! in_array('*', $returning, true) && $candidates !== []) {
			$fields = $cmd->logicalOperation === ChangeOperation::Delete ? [] : $updatedFields;
			$readbackFields = array_values(array_unique([...$returning, ...$readbackKey, ...$fields]));
		}
		$dbCmd = PersistenceCommand::update(
			table: $col->getTable(),
			values: $this->storage->encode($col, $resolvedValues),
			conditions: $dbConditions,
			all: $cmd->allowsAll(),
			returning: $this->storage->columns($col, $readbackFields),
		);

		$request = $dbCmd;
		if ($readbackKey !== []) {
			$request = $dbCmd->withIdentity(new WriteIdentity($this->storage->columns($col, $readbackKey)));
		}
		if ($guarded && $lockAllMatches) {
			// Evaluate the result scope after writing. The original selection may no longer match.
			$request = $dbCmd->readBackBy(...$this->storage->columns($col, $readbackKey))->requiring(function () use ($col, $scope): ConditionList {
				$conditions = new ConditionList();
				$this->access->guard($col, $scope, $conditions);

				return $conditions;
			});
		}

		try {
			$writeResult = $this->database->execute($request);
		} catch (ReadbackConditionException) {
			$this->access->deny();
		}
		$affected = $writeResult->affectedRows;
		$matched = $writeResult->matchedRows ?? $affected;
		if ($matched === 0 && $verifyMatch) {
			$this->access?->deny();
		}
		$returnedRows = $writeResult->rows;
		if ($guarded && $matched > 0) {
			if (count($returnedRows) !== $matched) {
				$this->access->deny();
			}
			if (! $lockAllMatches) {
				$this->access->verifyRows($col, $scope, $returnedRows);
			}
		}
		$returnedRows = $this->decodeRows($col, $returnedRows);
		$outcomeRows = $returnedRows !== []
			? $returnedRows
			: ($matched > 0 ? [$resolvedValues] : []);

		if ($readbackFields !== $returning) {
			$outcomeFields = array_fill_keys($returning, true);
			$outcomeRows = array_map(static fn (array $row): array => array_intersect_key($row, $outcomeFields), $outcomeRows);
		}

		$outcome = new Outcome(
			$cmd,
			affectedRows: $affected,
			matchedRows: $readback === WriteReadback::Locked ? $writeResult->matchedRows : $matched,
			rows: $outcomeRows,
		);

		// A locked tracked match may already contain the requested value in storage.
		$preselected = ! $lockAllMatches && $record === null
			&& ($guarded || $generated !== [] || ($readback === WriteReadback::Locked && $candidates !== []));
		if ($matched === 0 && (! $preselected || $cmd->logicalOperation === ChangeOperation::Delete)) {
			$this->attempt->recordOutcome($outcome);

			return $outcome;
		}

		if ($record !== null) {
			$this->attempt->recordOutcome(
				$outcome,
				$cmd->logicalOperation === ChangeOperation::Delete ? null : array_replace($resolvedValues, $returnedRows[0] ?? []),
			);

			return $outcome;
		}

		$this->attempt->recordOutcome($outcome);
		if ($readbackKey !== []) {
			$this->publication->stageBulkReadback(
				$cmd,
				$unidentifiable === [] ? $candidates : [...$candidates, ...$unidentifiable],
				$readbackKey,
				$updatedFields,
				$returnedRows,
				$preselected,
			);
		} elseif ($cmd->logicalOperation === ChangeOperation::Delete) {
			$this->publication->stageBulkRemoval($candidates, $unidentifiable);
		} else {
			$this->publication->stageBulkUpdate(
				$col,
				$updatedFields,
				$candidates,
				$unidentifiable,
				$guarded ? $col->getPrimaryKey() : [],
				$returnedRows,
				$readback,
			);
		}

		return $outcome;
	}

	/**
	 * @param array<string, mixed> $identity
	 * @param array<string, mixed> $values
	 * @param list<string> $generated
	 */
	private function execIdentityUpdate(
		Command $cmd,
		Record $record,
		array $identity,
		ConditionList $conditions,
		?ConditionList $postConditions,
		array $values,
		array $generated,
		bool $verifyMatch,
	): Outcome {
		$col = $record->collection;
		$keyColumns = array_keys($identity);
		$returning = $cmd->returning->all();
		$allColumns = in_array('*', $returning, true);
		$outcomeColumns = $returning !== [] ? $returning : match (true) {
			$postConditions !== null => $keyColumns,
			$generated !== [] => [...$generated, ...$keyColumns],
			default => array_keys($values),
		};
		$columns = $allColumns
			? ['*']
			: array_values(array_unique([...$outcomeColumns, ...$keyColumns, ...array_keys($values), ...$generated]));
		$dbCmd = PersistenceCommand::update(
			table: $col->getTable(),
			values: $this->storage->encode($col, array_diff_key($values, $identity)),
			conditions: $conditions,
			all: $cmd->allowsAll(),
			returning: $this->storage->columns($col, $columns),
		);
		$result = $this->database->executeUpdateByKey($dbCmd, $this->storage->encode($col, $identity), $postConditions);
		if ($result->matchedRows === 0 && $verifyMatch) {
			$this->access?->deny();
		}
		$row = $result->firstRow();
		if ($result->matchedRows === 1 && $row === null) {
			if ($postConditions !== null) {
				$this->access->deny();
			}

			throw new RuntimeException("UPDATE on '{$col->getName()}' could not re-read the matched row by its primary key.");
		}

		$rows = [];
		$finalValues = [];
		if ($row !== null) {
			$finalValues = $this->storage->decode($col, $row);
			foreach ($values as $column => $value) {
				$stored = $finalValues[$column] ?? null;
				// Keep the supplied date object when storage confirms the same value.
				if ($value instanceof DateTimeInterface && $stored instanceof $value && $stored == $value) {
					$finalValues[$column] = $value;
				}
			}
			$rows[] = $allColumns ? $finalValues : array_intersect_key($finalValues, array_fill_keys($outcomeColumns, true));
		}

		$outcome = new Outcome($cmd, affectedRows: $result->affectedRows, matchedRows: $result->matchedRows, rows: $rows);
		$this->attempt->recordOutcome($outcome, $row !== null && $cmd->logicalOperation !== ChangeOperation::Delete ? $finalValues : null);

		return $outcome;
	}

	/** @param list<DeleteHook> $hooks */
	private function execDelete(Command $cmd, ConditionList $dbConditions, array $hooks, bool $verifyMatch): Outcome
	{
		$col = $cmd->collection();
		$requested = $cmd->returning->all();
		$columns = $requested;
		$views = [];
		$tracked = [];
		if ($hooks !== [] || $this->access?->requiresDeleteKeys($cmd)) {
			if (! $col->hasPrimaryKey()) {
				throw new LogicException('Affected records require a primary key.');
			}
			$columns = [...$columns, ...$col->getPrimaryKey()];
			if ($cmd->record() === null) {
				$tracked = $this->publication->bulkCandidates($col, $dbConditions);
			}
		}
		foreach ($hooks as $hook) {
			$fields = array_values(array_unique([...$col->getPrimaryKey(), ...$hook->fields()]));
			foreach ($fields as $field) {
				if ($col->getField($field)?->isHidden() !== false) {
					throw new InvalidArgumentException("Cannot return field '{$field}'.");
				}
			}
			$this->access?->authorizeDeleteFields($col, $fields, $dbConditions);
			$views[] = [$hook->handler, $fields];
			$columns = [...$columns, ...$fields];
		}

		$dbCmd = PersistenceCommand::delete(
			table: $col->getTable(),
			conditions: $dbConditions,
			all: $cmd->allowsAll(),
			returning: in_array('*', $columns, true) ? ['*'] : $this->storage->columns($col, array_values(array_unique($columns))),
		);
		if ($columns !== [] && $col->hasPrimaryKey()) {
			$dbCmd = $dbCmd->withIdentity(new WriteIdentity($col->getPrimaryKeyColumns()));
		}
		$result = $this->database->execute($dbCmd);
		$affected = $result->affectedRows;
		if ($affected === 0 && $verifyMatch) {
			$this->access?->deny();
		}

		$rows = $this->decodeRows($col, $result->rows);
		if ($columns !== [] && count($rows) !== $affected) {
			throw new LogicException('DELETE did not return every affected row.');
		}
		$this->access?->authorizeDeletedKeys($cmd, $rows);
		$project = static function (array $fields) use ($cmd, $affected, $rows): Outcome {
			$mask = array_fill_keys($fields, true);
			$visible = isset($mask['*']) ? $rows : ($fields === [] ? [] : array_map(
				static fn (array $row): array => array_intersect_key($row, $mask),
				$rows,
			));

			return new Outcome($cmd, $affected, matchedRows: $affected, rows: $visible);
		};
		$outcome = $project($requested);
		$this->attempt->recordOutcome($outcome);
		if ($affected > 0 && $cmd->record() === null) {
			$this->publication->stageBulkDelete($cmd, $dbConditions, $tracked, $rows);
		}
		foreach ($views as [$handler, $fields]) {
			AfterExecution::dispatch([$handler], $project($fields), $this->attempt);
		}

		return $outcome;
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	private function decodeRows(CollectionInterface $collection, array $rows): array
	{
		return array_map(fn (array $row): array => $this->storage->decode($collection, $row), $rows);
	}

	/** @param array<string, mixed> $key */
	private function addIdentityConditions(ConditionList $conditions, array $key): void
	{
		foreach ($key as $column => $value) {
			$conditions->add(Expr::column($column)->eq($value), 'identity');
		}
	}

	/**
	 * Resolves physical conditions while preserving their tags and metadata.
	 */
	private function appendResolvedConditions(
		ConditionList $target,
		Command $command,
	): void {
		$collection = $command->collection();
		$rawTable = $collection->getTable();
		$qualifier = SchemaNaming::tableName($this->database->table($rawTable)->qualifiedName());
		$resolve = new ExprRewriter(function (ValueExpressionInterface $expr) use ($rawTable, $qualifier): ValueExpressionInterface {
			if ($expr instanceof LiteralExpr && $expr->value instanceof ValueRef) {
				$ref = $expr->value;
				$collection = $ref->record->collection;
				$column = $ref->fieldName();
				$value = $this->attempt->readReference($ref);

				return new LiteralExpr(array_values($this->storage->encode($collection, [$column => $value]))[0]);
			}
			if ($rawTable !== $qualifier && $expr instanceof ColumnExpr && $expr->qualifier === $rawTable) {
				return new ColumnExpr($expr->name, $qualifier);
			}

			return $expr;
		});
		foreach ($command->conditions()->getItems() as $item) {
			if ($command->realizedItems() !== [] && $item->hasAnyTag(ConditionTag::CORRELATION, 'relation.guard', 'relation.replace_except')) {
				$condition = $this->encodeRelationCondition($collection, $item->getCondition());
				$item = new ConditionItem($condition, $item->getTagSet(), $item->getMeta());
			}
			$target->addItem($resolve->item($item));
		}
	}

	/** Relationship guards carry the PHP values of their endpoints. */
	private function encodeRelationCondition(CollectionInterface $collection, ConditionInterface $condition): ConditionInterface
	{
		if ($condition instanceof NotCondition) {
			return new NotCondition($this->encodeRelationCondition($collection, $condition->condition));
		}
		if ($condition instanceof LogicalCondition) {
			return new LogicalCondition($condition->operator, array_map(
				fn (ConditionInterface $part): ConditionInterface => $this->encodeRelationCondition($collection, $part),
				$condition->conditions,
			));
		}
		if ($condition instanceof ComparisonCondition && $condition->left instanceof FieldRef && $condition->right instanceof LiteralExpr) {
			$column = $condition->left->logicalName;
			$value = $this->resolveValue($condition->right->value);

			return new ComparisonCondition(
				$condition->left,
				$condition->operator,
				new LiteralExpr(array_values($this->storage->encode($collection, [$column => $value]))[0]),
			);
		}

		return $condition;
	}

	/**
	 * Resolve references while preserving logical names.
	 *
	 * @param array<string, mixed> $map
	 * @return array<string, mixed>
	 */
	private function resolveValues(array $map): array
	{
		$out = [];
		foreach ($map as $field => $v) {
			$out[$field] = $this->resolveValue($v);
		}

		return $out;
	}

	/**
	 * @param array<string, mixed> $resolved
	 * @param list<array{0: string, 1: mixed}> $agreements
	 */
	private function assertAgreements(CollectionInterface $col, array $resolved, array $agreements): void
	{
		foreach ($agreements as [$field, $expected]) {
			$resolvedExpected = $this->resolveValue($expected);
			if (! array_key_exists($field, $resolved) || $resolved[$field] !== $resolvedExpected) {
				throw new RuntimeException("Shared column agreement failed on '{$col->getName()}.{$field}'.");
			}
		}
	}

	private function resolveValue(mixed $value): mixed
	{
		return $value instanceof ValueRef ? $this->attempt->readReference($value) : $value;
	}
}
