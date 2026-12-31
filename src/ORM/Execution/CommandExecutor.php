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
use function in_array;
use InvalidArgumentException;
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
		$col = $cmd->getCollection();
		$record = $cmd->getRecord();
		$record = $record === null ? null : $this->attempt->getResult($record);
		$authorizedFields = [];
		$scope = null;
		$creation = $this->attempt->nestedCreationFor($cmd);
		if ($this->access !== null && $creation === null) {
			$authorizedFields = $this->resolveValues($cmd->getAuthorizedValues());
			$identity = $record?->getKey()?->getValues();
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
				$identityKey = $record->getKey() ?? throw new RuntimeException("Record '{$col->getName()}' lacks primary key.");
				if ($cmd->kind === ChangeOperation::Update
					&& ($cmd->logicalOperation === ChangeOperation::Update || ($scope !== null && $scope->activeForRoot($col) !== []))
				) {
					$keyedIdentity = $identityKey->getValues();
				} else {
					$conditions = $identityKey->getWhereConditions(translate: $this->storage->encode(...));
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
		$verifyMatch = ! $cmd->getExpectedRows()->accepts(0)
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
		$record = $cmd->getRecord() ?? throw new RuntimeException('Create command requires a Record target.');
		$col = $record->collection;
		$table = $col->getTable();
		if ($creation === null && $before !== []) {
			BeforeExecution::dispatch($before, $cmd, $this->attempt);
		}
		$resolved = $this->resolveValues($cmd->values->getAll());
		$resolved = $generators?->finish($cmd, $this->attempt, $resolved, $this->publication->getWorkingValues()) ?? $resolved;
		$this->assertAgreements($col, $resolved, $cmd->getAgreements());
		$access = $this->access;
		$nested = null;
		if ($creation !== null && $access !== null) {
			$original = $this->resolveValues($creation->values);
			$captured = $this->resolveValues($cmd->getAuthorizedValues()) + $original;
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

		$pkCols = $col->hasPrimaryKey() ? $col->getPrimaryKey() : [];
		$singlePk = \count($pkCols) === 1 ? $pkCols[0] : null;
		$missingPk = $singlePk !== null && ! isset($resolved[$singlePk]) ? $singlePk : null;

		$returning = $cmd->returning->getAll();
		$expected = [];
		foreach ($generators?->databaseFields() ?? [] as $column) {
			if (! isset($resolved[$column])) {
				unset($resolved[$column]);
				$expected[] = $column;
			}
		}
		// A composite key may contain a database default without a configured generator.
		foreach ($pkCols as $field) {
			if (! isset($resolved[$field]) && ! in_array($field, $expected, true)) {
				$expected[] = $field;
			}
		}
		$autoIncrement = false;
		$sequence = null;
		if ($missingPk !== null) {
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
		$match = $this->storage->columns($col, $cmd->getRecoveryFields());
		$ignore = $match !== [];
		$projection = [];
		if ($ignore) {
			// Existing rows contribute only the fields needed by this write and its dependents.
			$projection = $this->storage->columns($col, [
				...$pkCols,
				...array_keys($resolved),
				...$cmd->getRecoveryFields(),
				...$this->attempt->getReferencedFields($cmd),
				...$expected,
				...($cmd->returning->has('*') ? $col->getVisibleFields() : $returning),
			]);
		}
		$returning = $cmd->returning->has('*') ? ['*'] : $this->storage->columns($col, [...$returning, ...$expected]);
		$expected = $this->storage->columns($col, $expected);
		$missingPk = $missingPk === null ? null : StorageValues::column($col, $missingPk);
		$storedValues = $this->storage->encode($col, $resolved);
		$fetched = null;
		if ($match !== [] && ! $this->database->dialect()->supportsOnConflictDoNothing()) {
			$fetched = $this->recover($col, $storedValues, $match, $projection);
			$ignore = false;
		}
		$dbCmd = $resolved === [] && ! $ignore
			? PersistenceCommand::insertDefaults($table, returning: $returning, generatedIdColumn: $missingPk)
			: PersistenceCommand::insert(
				table: $table,
				values: $storedValues,
				returning: $returning,
				conflictColumns: $ignore ? [] : null,
				generatedIdColumn: $missingPk,
			);

		$writeResult = $fetched === null ? $this->database->executeInsert($dbCmd, $col->getUniqueKeyColumns(), $autoIncrement, $sequence) : null;
		$affected = $writeResult?->affectedRows ?? 0;
		$returnedRow = $writeResult?->firstRow() ?? [];
		if ($affected === 0 && $match !== []) {
			$fetched ??= $this->recover($col, $storedValues, $match, $projection)
				?? throw new RuntimeException("No matching row for ignored INSERT on '{$col->getName()}'.");
			$returnedRow = $fetched;
		} elseif ($missingPk !== null && ! isset($returnedRow[$missingPk]) && $writeResult?->generatedId !== null) {
			$returnedRow[$missingPk] = $writeResult->generatedId;
		}

		if ($affected > 0 && array_diff($expected, array_keys($returnedRow)) !== []) {
			throw new RuntimeException("Database-generated INSERT on '{$col->getName()}' requires RETURNING or a stable unique key.");
		}

		if ($scope !== null) {
			$access?->verifyRows($col, $scope, [$fetched ?? array_replace($storedValues, $returnedRow)]);
		}

		$row = $this->storage->decode($col, $returnedRow);
		$resolved = $fetched === null ? array_replace($resolved, $row) : $row;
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
			if (! is_scalar($pkVal)) {
				throw new RuntimeException("Database-generated INSERT on '{$col->getName()}' did not produce a valid primary key.");
			}
			$generatedKey = $col->getKey($pkVal);
		}

		$outcome = new Outcome(
			$cmd,
			affectedRows: $affected,
			matchedRows: $fetched !== null ? 1 : $affected,
			generatedKey: $generatedKey,
			rows: [$resolved],
		);
		if ($outcome->insertResult !== null) {
			if ($col->hasPrimaryKey() && $outcome->getKey() === null) {
				throw new RuntimeException("INSERT on '{$col->getName()}' did not produce a complete primary key.");
			}
			if ($outcome->wasRecovered()) {
				$access?->authorizeRecovery($outcome->insertResult);
				$this->assertAgreements($col, $resolved, $cmd->getAgreements());
			}
			$this->publication->stageInsert($outcome);
		}
		$this->attempt->recordOutcome($outcome);

		return $outcome;
	}

	/**
	 * @param array<string, mixed> $resolved
	 * @param list<string> $required Additional columns that must agree with the unique match.
	 * @param list<string> $projection
	 * @return array<string, mixed>|null
	 */
	private function recover(CollectionInterface $col, array $resolved, array $required, array $projection): ?array
	{
		$keys = [];
		foreach ($col->getUniqueKeyColumns() as $key) {
			$tuple = [];
			foreach ($key as $column) {
				if (! isset($resolved[$column])) {
					continue 2;
				}
				$tuple[] = Expr::column($column)->eq($resolved[$column]);
			}
			$keys[] = Expr::and(...$tuple);
		}
		if ($keys === []) {
			return null;
		}

		// A primary key and a secondary key can conflict with two different rows.
		$query = $this->database->table($col->getTable())->select(...$projection)->where(Expr::or(...$keys))->limit(2);
		$rows = $query->fetchAll();
		if (count($rows) > 1) {
			throw new RuntimeException("Ambiguous INSERT conflict on '{$col->getName()}'.");
		}
		if ($rows === []) {
			return null;
		}
		$verify = false;
		foreach ($required as $column) {
			if (! isset($resolved[$column])) {
				return null;
			}
			if ($rows[0][$column] !== $resolved[$column]) {
				$verify = true;
				// Let the database decide equality for driver types and collations.
				$query->where(Expr::column($column)->eq($resolved[$column]));
			}
		}

		return $verify ? $query->fetchOne() : $rows[0];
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
		$col = $cmd->getCollection();
		$resolvedValues = $this->resolveValues($cmd->values->getAll());
		$resolvedValues = $generators?->finish($cmd, $this->attempt, $resolvedValues, $this->publication->getWorkingValues()) ?? $resolvedValues;
		$this->assertAgreements($col, $resolvedValues, $cmd->getAgreements());

		$record = $cmd->getRecord();
		$identity = $updateIdentity ?? ($record === null ? [] : $this->attempt->getResult($record)->getKey()?->getValues() ?? []);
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
		$returning = $cmd->returning->getAll();
		if ($guarded) {
			$returning = array_values(array_unique([...$returning, ...$col->getPrimaryKey()]));
		}
		$candidates = $record === null ? $this->publication->getBulkCandidates($col, $dbConditions) : [];
		$readback = WriteReadback::forBulkUpdate($this->database);
		$lockAllMatches = $readback === WriteReadback::Locked && ($returning !== [] || $generated !== []);
		$readbackKey = $returning !== [] || $generated !== [] ? $this->publication->getStableUpdateKey($col, $updatedFields) : [];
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
		$returnedRows = $this->storage->decodeRows($col, $returnedRows);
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
		$this->attempt->recordOutcome($outcome);

		// A locked tracked match may already contain the requested value in storage.
		$preselected = ! $lockAllMatches && $record === null
			&& ($guarded || $generated !== [] || ($readback === WriteReadback::Locked && $candidates !== []));
		if ($matched === 0 && (! $preselected || $cmd->logicalOperation === ChangeOperation::Delete)) {
			return $outcome;
		}

		if ($readbackKey !== [] && $record === null) {
			$this->publication->stageBulkReadback(
				$cmd,
				$unidentifiable === [] ? $candidates : [...$candidates, ...$unidentifiable],
				$readbackKey,
				$updatedFields,
				$returnedRows,
				$preselected,
			);
		} elseif ($cmd->logicalOperation === ChangeOperation::Delete) {
			if ($record !== null) {
				$this->publication->stageDelete($cmd, $dbConditions);
			} else {
				$this->publication->stageBulkRemoval($candidates, $unidentifiable);
			}
		} elseif ($record !== null) {
			$this->publication->stageUpdate($record, array_replace($resolvedValues, $returnedRows[0] ?? []));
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
		$returning = $cmd->returning->getAll();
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
			$rows[] = $allColumns ? $finalValues : array_intersect_key($finalValues, array_fill_keys($outcomeColumns, true));
		}

		$outcome = new Outcome($cmd, affectedRows: $result->affectedRows, matchedRows: $result->matchedRows, rows: $rows);
		$this->attempt->recordOutcome($outcome);
		if ($row !== null) {
			if ($cmd->logicalOperation === ChangeOperation::Delete) {
				$this->publication->stageDelete($cmd, $conditions);
			} else {
				$this->publication->stageUpdate($record, $finalValues);
			}
		}

		return $outcome;
	}

	/** @param list<DeleteHook> $hooks */
	private function execDelete(Command $cmd, ConditionList $dbConditions, array $hooks, bool $verifyMatch): Outcome
	{
		$col = $cmd->getCollection();
		$requested = $cmd->returning->getAll();
		$columns = $requested;
		$views = [];
		$tracked = [];
		if ($hooks !== [] || $this->access?->requiresDeleteKeys($cmd)) {
			if (! $col->hasPrimaryKey()) {
				throw new LogicException('Affected records require a primary key.');
			}
			$columns = [...$columns, ...$col->getPrimaryKey()];
			if ($cmd->getRecord() === null) {
				$tracked = $this->publication->getBulkCandidates($col, $dbConditions);
			}
		}
		foreach ($hooks as $hook) {
			$fields = array_values(array_unique([...$col->getPrimaryKey(), ...$hook->getFields()]));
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

		$rows = $this->storage->decodeRows($col, $result->rows);
		if ($columns !== [] && count($rows) !== $affected) {
			throw new LogicException('DELETE did not return every affected row.');
		}
		$this->access?->authorizeDeletedKeys($cmd, $rows, $this->attempt);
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
		if ($affected > 0) {
			$this->publication->stageDelete($cmd, $dbConditions, $tracked, $rows);
		}
		foreach ($views as [$handler, $fields]) {
			AfterExecution::dispatch([$handler], $project($fields), $this->attempt);
		}

		return $outcome;
	}

	/**
	 * Resolves physical conditions while preserving their tags and metadata.
	 */
	private function appendResolvedConditions(
		ConditionList $target,
		Command $command,
	): void {
		$collection = $command->getCollection();
		$rawTable = $collection->getTable();
		$qualifier = SchemaNaming::tableName($this->database->table($rawTable)->qualifiedName());
		$resolve = new ExprRewriter(function (ValueExpressionInterface $expr) use ($rawTable, $qualifier): ValueExpressionInterface {
			if ($expr instanceof LiteralExpr && $expr->value instanceof ValueRef) {
				$ref = $expr->value;
				$collection = $ref->record->collection;
				$column = $ref->getFieldName();
				$value = $this->publication->readReference($ref);

				return new LiteralExpr($this->storage->encodeValue($collection, $column, $value));
			}
			if ($rawTable !== $qualifier && $expr instanceof ColumnExpr && $expr->qualifier === $rawTable) {
				return new ColumnExpr($expr->name, $qualifier);
			}

			return $expr;
		});
		foreach ($command->getConditions()->getItems() as $item) {
			if ($command->getRealizedItems() !== [] && $item->hasAnyTag(ConditionTag::CORRELATION, 'relation.guard', 'relation.replace_except')) {
				$condition = $this->encodeRelationCondition($collection, $item->getCondition());
				$item = new ConditionItem($condition, $item->getTagSet(), $item->getMeta());
			}
			$target->addItem($resolve->item($item));
		}
	}

	/** Relation guards carry canonical endpoint values until the driver boundary. */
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
				new LiteralExpr($this->storage->encodeValue($collection, $column, $value)),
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
		return $value instanceof ValueRef ? $this->publication->readReference($value) : $value;
	}
}
