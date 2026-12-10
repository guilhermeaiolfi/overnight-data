<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema;

use DateTimeInterface;
use LogicException;
use ON\Data\Database\Schema\Exception\SchemaException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Definition\Relation\ForeignKeySpec;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\StorageType;

final class RegistrySchemaBuilder
{
	private ConversionGateway $gateway;

	public function __construct(?ConversionGateway $gateway = null)
	{
		$this->gateway = $gateway ?? ConversionGateway::createDefault();
	}

	/**
	 * @param string|list<string>|null $databases
	 */
	public function build(
		Registry $registry,
		string|array|null $databases = null,
		string $tablePrefix = '',
	): DatabaseSchema {
		$included = $this->filterCollections($registry, $databases);
		$tableNames = [];
		$seenTables = [];

		foreach ($included as $name => $collection) {
			$rawTable = $collection->getTable();
			$baseTable = $rawTable !== '' ? $rawTable : $collection->getName();
			$tableName = SchemaNaming::qualifyTable($baseTable, $tablePrefix);
			if (isset($seenTables[$tableName])) {
				throw new SchemaException(sprintf(
					'Collections "%s" and "%s" both map to table "%s".',
					$seenTables[$tableName],
					$name,
					$tableName,
				));
			}
			$seenTables[$tableName] = $name;
			$tableNames[$name] = $tableName;
		}

		$foreignKeysByTable = $this->collectForeignKeys($registry, $included, $tableNames);

		$tables = [];
		foreach ($included as $name => $collection) {
			$tableName = $tableNames[$name];
			$primaryKey = $collection->hasPrimaryKey() ? $collection->getPrimaryKeyColumns() : [];
			$columns = $this->buildColumns($collection);
			$indexes = $this->buildIndexes($collection, $tableName, $primaryKey);
			$foreignKeys = $foreignKeysByTable[$tableName] ?? [];

			$tables[$tableName] = new TableSchema(
				name: $tableName,
				columns: $columns,
				primaryKey: $primaryKey,
				indexes: $indexes,
				foreignKeys: $foreignKeys,
			);
		}

		return new DatabaseSchema($tables);
	}

	/**
	 * @param string|list<string>|null $databases
	 * @return array<string, CollectionInterface>
	 */
	private function filterCollections(Registry $registry, string|array|null $databases): array
	{
		$included = [];
		foreach ($registry->getCollections() as $name => $collection) {
			if ($databases === null) {
				$included[$name] = $collection;

				continue;
			}

			$collectionDb = $collection->getDatabase();
			$matches = is_string($databases)
				? $collectionDb === $databases
				: in_array($collectionDb, $databases, true);

			if ($matches) {
				$included[$name] = $collection;
			}
		}

		return $included;
	}

	/**
	 * @return array<string, ColumnSchema>
	 */
	private function buildColumns(CollectionInterface $collection): array
	{
		$columns = [];
		foreach ($collection->getFields() as $field) {
			$columnName = $field->getColumn();
			if (isset($columns[$columnName])) {
				throw new SchemaException(sprintf(
					'Collection "%s" maps multiple fields to column "%s".',
					$collection->getName(),
					$columnName,
				));
			}

			[$storageType, $rawType] = $this->resolveColumnType($collection, $field);
			$nullable = $field->isNullable() && ! $field->isPrimaryKey();
			$hasDefault = $field->hasDefault();
			$default = $hasDefault ? $field->getDefault() : null;

			$columns[$columnName] = new ColumnSchema(
				name: $columnName,
				storageType: $storageType,
				rawType: $rawType,
				nullable: $nullable,
				hasDefault: $hasDefault,
				default: $default,
				autoIncrement: $field->isAutoIncrement(),
			);
		}

		return $columns;
	}

	/**
	 * @return array{0: ?StorageType, 1: ?string}
	 */
	private function resolveColumnType(CollectionInterface $collection, FieldInterface $field): array
	{
		$explicit = $field->getDataType();
		if ($explicit instanceof StorageType) {
			return [$explicit, null];
		}

		if (is_string($explicit) && trim($explicit) !== '') {
			return [null, trim($explicit)];
		}

		$type = $field->getType();
		if (class_exists($type) && is_subclass_of($type, DateTimeInterface::class)) {
			return [StorageType::datetime(), null];
		}

		$resolved = $this->gateway->resolveStorageType($field);
		if ($resolved !== null) {
			return [$resolved, null];
		}

		throw new SchemaException(sprintf(
			'Cannot resolve storage type for field "%s.%s" (type "%s"). Implement StorageTypeProviderInterface or set dataType().',
			$collection->getName(),
			$field->getName(),
			$type,
		));
	}

	/**
	 * @param list<string> $primaryKey
	 * @return list<IndexSchema>
	 */
	private function buildIndexes(CollectionInterface $collection, string $tableName, array $primaryKey): array
	{
		$singlePkColumn = count($primaryKey) === 1 ? $primaryKey[0] : null;
		$indexes = [];
		$seenAutoSignatures = [];
		$seenExplicitNames = [];

		$addIndex = static function (
			?string $explicitName,
			array $columns,
			bool $unique,
		) use ($tableName, &$indexes, &$seenAutoSignatures, &$seenExplicitNames): void {
			if ($columns === []) {
				return;
			}

			/** @var non-empty-list<string> $columns */
			$signature = ($unique ? 'U:' : 'I:') . implode(',', $columns);
			if ($explicitName === null) {
				if (isset($seenAutoSignatures[$signature])) {
					return;
				}

				$name = SchemaNaming::indexName($tableName, $columns, $unique);
				$seenAutoSignatures[$signature] = true;
				$indexes[] = new IndexSchema($name, $columns, $unique, true);

				return;
			}

			if (isset($seenExplicitNames[$explicitName])) {
				throw new SchemaException(sprintf('Duplicate index name "%s" on table "%s".', $explicitName, $tableName));
			}

			$seenExplicitNames[$explicitName] = true;
			$seenAutoSignatures[$signature] = true;
			$indexes[] = new IndexSchema($explicitName, $columns, $unique, false);
		};

		foreach ($collection->getFields() as $field) {
			$column = $field->getColumn();
			if ($column === $singlePkColumn) {
				continue;
			}

			if ($field->isUnique()) {
				$addIndex(null, [$column], true);
			} elseif ($field->isIndexed()) {
				$addIndex(null, [$column], false);
			}
		}

		foreach ($collection->getIndexes() as $entry) {
			$columns = [];
			foreach ($entry['fields'] as $fieldName) {
				$field = $collection->getField($fieldName);
				if ($field === null) {
					throw new SchemaException(sprintf(
						'Index on collection "%s" references unknown field "%s".',
						$collection->getName(),
						$fieldName,
					));
				}

				$columns[] = $field->getColumn();
			}

			$addIndex($entry['name'], $columns, $entry['unique']);
		}

		return $indexes;
	}

	/**
	 * @param array<string, CollectionInterface> $included
	 * @param array<string, string> $tableNames
	 * @return array<string, list<ForeignKeySchema>>
	 */
	private function collectForeignKeys(
		Registry $registry,
		array $included,
		array $tableNames,
	): array {
		/** @var array<string, array{
		 *     owningTable: string,
		 *     columns: non-empty-list<string>,
		 *     referencedTable: string,
		 *     referencedColumns: non-empty-list<string>,
		 *     suppressed: bool,
		 *     sources: list<array{label: string, onDelete: ?ForeignKeyAction, onUpdate: ?ForeignKeyAction}>
		 * }> $candidates
		 */
		$candidates = [];

		foreach ($included as $collection) {
			foreach ($collection->getRelations() as $relation) {
				if ($relation->getPersistencePlanner() === null) {
					continue;
				}

				$targetName = $relation->getCollectionName();
				if ($registry->getCollection($targetName) === null) {
					throw new SchemaException(sprintf(
						'Relation "%s.%s" references unknown collection "%s".',
						$collection->getName(),
						$relation->getName(),
						$targetName,
					));
				}

				try {
					$specs = $relation->getForeignKeySpecs();
				} catch (LogicException $exception) {
					throw new SchemaException(sprintf(
						'Invalid foreign key metadata on relation "%s.%s": %s',
						$collection->getName(),
						$relation->getName(),
						$exception->getMessage(),
					), 0, $exception);
				}

				foreach ($specs as $spec) {
					$this->addForeignKeySpec($spec, $registry, $included, $tableNames, $relation, $candidates);
				}
			}
		}

		$byTable = [];
		foreach ($candidates as $candidate) {
			if ($candidate['suppressed']) {
				continue;
			}

			$onDelete = self::resolveAction($candidate['sources'], 'onDelete', $candidate['owningTable']);
			$onUpdate = self::resolveAction($candidate['sources'], 'onUpdate', $candidate['owningTable']);
			$fkName = SchemaNaming::foreignKeyName($candidate['owningTable'], $candidate['columns']);

			$byTable[$candidate['owningTable']][] = new ForeignKeySchema(
				name: $fkName,
				columns: $candidate['columns'],
				referencedTable: $candidate['referencedTable'],
				referencedColumns: $candidate['referencedColumns'],
				onDelete: $onDelete,
				onUpdate: $onUpdate,
			);
		}

		return $byTable;
	}

	/**
	 * @param array<string, CollectionInterface> $included
	 * @param array<string, string> $tableNames
	 * @param array<string, array{
	 *     owningTable: string,
	 *     columns: non-empty-list<string>,
	 *     referencedTable: string,
	 *     referencedColumns: non-empty-list<string>,
	 *     suppressed: bool,
	 *     sources: list<array{label: string, onDelete: ?ForeignKeyAction, onUpdate: ?ForeignKeyAction}>
	 * }> $candidates
	 */
	private function addForeignKeySpec(
		ForeignKeySpec $spec,
		Registry $registry,
		array $included,
		array $tableNames,
		RelationInterface $relation,
		array &$candidates,
	): void {
		$owning = $registry->getCollection($spec->owningCollection);
		if ($owning === null) {
			throw new SchemaException(sprintf(
				'Relation "%s.%s" references unknown owning collection "%s".',
				$relation->getParent()->getName(),
				$relation->getName(),
				$spec->owningCollection,
			));
		}

		$referenced = $registry->getCollection($spec->referencedCollection);
		if ($referenced === null) {
			throw new SchemaException(sprintf(
				'Relation "%s.%s" references unknown target collection "%s".',
				$relation->getParent()->getName(),
				$relation->getName(),
				$spec->referencedCollection,
			));
		}

		if (! isset($included[$owning->getName()], $included[$referenced->getName()])) {
			return;
		}

		$owningTable = $tableNames[$owning->getName()];
		$referencedTable = $tableNames[$referenced->getName()];
		$columns = self::resolveColumns($owning, $spec->owningFields, $relation);
		$referencedColumns = self::resolveColumns($referenced, $spec->referencedFields, $relation);

		if (count($columns) !== count($referencedColumns)) {
			throw new SchemaException(sprintf(
				'Relation "%s.%s" foreign key column count mismatch (%d vs %d).',
				$relation->getParent()->getName(),
				$relation->getName(),
				count($columns),
				count($referencedColumns),
			));
		}

		$signature = sprintf(
			'%s(%s)->%s(%s)',
			$owningTable,
			implode(',', $columns),
			$referencedTable,
			implode(',', $referencedColumns),
		);

		if (! isset($candidates[$signature])) {
			$candidates[$signature] = [
				'owningTable' => $owningTable,
				'columns' => $columns,
				'referencedTable' => $referencedTable,
				'referencedColumns' => $referencedColumns,
				'suppressed' => false,
				'sources' => [],
			];
		}

		if (! $spec->enabled) {
			$candidates[$signature]['suppressed'] = true;
		}

		$candidates[$signature]['sources'][] = [
			'label' => $spec->sourceLabel,
			'onDelete' => $spec->onDelete,
			'onUpdate' => $spec->onUpdate,
		];
	}

	/**
	 * @param list<string> $fieldNames
	 * @return non-empty-list<string>
	 */
	private static function resolveColumns(
		CollectionInterface $collection,
		array $fieldNames,
		RelationInterface $relation,
	): array {
		if ($fieldNames === []) {
			throw new SchemaException(sprintf(
				'Relation "%s.%s" requires at least one key field on collection "%s".',
				$relation->getParent()->getName(),
				$relation->getName(),
				$collection->getName(),
			));
		}

		$columns = [];
		foreach ($fieldNames as $fieldName) {
			$field = $collection->getField($fieldName);
			if ($field === null) {
				throw new SchemaException(sprintf(
					'Relation "%s.%s" references unknown field "%s" on collection "%s".',
					$relation->getParent()->getName(),
					$relation->getName(),
					$fieldName,
					$collection->getName(),
				));
			}

			$columns[] = $field->getColumn();
		}

		return $columns;
	}

	/**
	 * @param list<array{label: string, onDelete: ?ForeignKeyAction, onUpdate: ?ForeignKeyAction}> $sources
	 * @param 'onDelete'|'onUpdate' $key
	 */
	private static function resolveAction(array $sources, string $key, string $owningTable): ForeignKeyAction
	{
		$chosen = null;
		$chosenSource = null;

		foreach ($sources as $source) {
			$action = $source[$key];
			if ($action === null) {
				continue;
			}

			if ($chosen !== null && $chosen !== $action) {
				throw new SchemaException(sprintf(
					'Conflicting foreign key %s actions on table "%s": "%s" declares %s while "%s" declares %s.',
					$key,
					$owningTable,
					$chosenSource,
					$chosen->value,
					$source['label'],
					$action->value,
				));
			}

			$chosen = $action;
			$chosenSource = $source['label'];
		}

		return $chosen ?? ForeignKeyAction::NO_ACTION;
	}
}
