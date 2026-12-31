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
		foreach ($registry->allCollections() as $name => $collection) {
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
		$byTable = [];
		foreach ($included as $name => $referenced) {
			try {
				$specs = $registry->getReferencingForeignKeys($name);
			} catch (LogicException $exception) {
				throw new SchemaException($exception->getMessage(), 0, $exception);
			}

			foreach ($specs as $spec) {
				$owning = $included[$spec->owningCollection] ?? null;
				if ($owning === null) {
					continue;
				}
				$table = $tableNames[$spec->owningCollection];
				$columns = self::resolveColumns($owning, $spec->owningFields, $spec->sourceLabel);
				$referencedColumns = self::resolveColumns($referenced, $spec->referencedFields, $spec->sourceLabel);
				if (count($columns) !== count($referencedColumns)) {
					throw new SchemaException("Relation '{$spec->sourceLabel}' foreign key column count mismatch.");
				}

				$byTable[$table][] = new ForeignKeySchema(
					name: SchemaNaming::foreignKeyName($table, $columns),
					columns: $columns,
					referencedTable: $tableNames[$name],
					referencedColumns: $referencedColumns,
					onDelete: $spec->onDelete ?? ForeignKeyAction::NO_ACTION,
					onUpdate: $spec->onUpdate ?? ForeignKeyAction::NO_ACTION,
				);
			}
		}

		return $byTable;
	}

	/**
	 * @param list<string> $fieldNames
	 * @return non-empty-list<string>
	 */
	private static function resolveColumns(
		CollectionInterface $collection,
		array $fieldNames,
		string $sourceLabel,
	): array {
		if ($fieldNames === []) {
			throw new SchemaException(sprintf(
				'Relation "%s" requires at least one key field on collection "%s".',
				$sourceLabel,
				$collection->getName(),
			));
		}

		$columns = [];
		foreach ($fieldNames as $fieldName) {
			$field = $collection->getField($fieldName);
			if ($field === null) {
				throw new SchemaException(sprintf(
					'Relation "%s" references unknown field "%s" on collection "%s".',
					$sourceLabel,
					$fieldName,
					$collection->getName(),
				));
			}

			$columns[] = $field->getColumn();
		}

		return $columns;
	}
}
