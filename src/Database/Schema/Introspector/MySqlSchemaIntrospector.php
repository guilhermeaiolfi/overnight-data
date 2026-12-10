<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Introspector;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Schema\ColumnSchema;
use ON\Data\Database\Schema\DatabaseSchema;
use ON\Data\Database\Schema\ForeignKeySchema;
use ON\Data\Database\Schema\IndexSchema;
use ON\Data\Database\Schema\TableSchema;
use ON\Data\Database\Schema\TypeNormalizer;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeKind;

final class MySqlSchemaIntrospector implements SchemaIntrospectorInterface
{
	public function introspect(ConnectionInterface $connection, ?array $tables = null): DatabaseSchema
	{
		if ($tables === []) {
			return new DatabaseSchema();
		}

		$family = $connection->family();
		$tableFilterSql = '';
		$params = [];
		if ($tables !== null) {
			$placeholders = implode(', ', array_fill(0, count($tables), '?'));
			$tableFilterSql = " AND TABLE_NAME IN ({$placeholders})";
			$params = array_values($tables);
		}

		$tableRows = $connection->fetchAll(
			"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'{$tableFilterSql} ORDER BY TABLE_NAME",
			$params,
		);

		$tableNames = [];
		foreach ($tableRows as $row) {
			$name = (string) ($row['TABLE_NAME'] ?? '');
			if ($name !== '') {
				$tableNames[] = $name;
			}
		}

		if ($tableNames === []) {
			return new DatabaseSchema();
		}

		$inPlaceholders = implode(', ', array_fill(0, count($tableNames), '?'));

		$columnRows = $connection->fetchAll(
			"SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
			 FROM information_schema.COLUMNS
			 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$inPlaceholders})
			 ORDER BY TABLE_NAME, ORDINAL_POSITION",
			$tableNames,
		);

		$statRows = $connection->fetchAll(
			"SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SEQ_IN_INDEX
			 FROM information_schema.STATISTICS
			 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$inPlaceholders})
			 ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX",
			$tableNames,
		);

		$fkRows = $connection->fetchAll(
			"SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
			        r.DELETE_RULE, r.UPDATE_RULE
			 FROM information_schema.KEY_COLUMN_USAGE k
			 INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r
			   ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
			  AND r.TABLE_NAME = k.TABLE_NAME
			  AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
			 WHERE k.TABLE_SCHEMA = DATABASE()
			   AND k.REFERENCED_TABLE_NAME IS NOT NULL
			   AND k.TABLE_NAME IN ({$inPlaceholders})
			 ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION",
			$tableNames,
		);

		$columnsByTable = [];
		foreach ($columnRows as $row) {
			$tableName = (string) $row['TABLE_NAME'];
			$colName = (string) $row['COLUMN_NAME'];
			$rawType = (string) ($row['COLUMN_TYPE'] ?? '');
			$normalizedType = TypeNormalizer::normalizeTypeString($family, $rawType);
			$storageType = TypeNormalizer::parseStorageType($family, $normalizedType);
			$extra = (string) ($row['EXTRA'] ?? '');
			$autoIncrement = stripos($extra, 'auto_increment') !== false;
			$nullable = strtoupper((string) ($row['IS_NULLABLE'] ?? 'NO')) === 'YES';

			[$hasDefault, $default] = $this->parseDefault(
				$row['COLUMN_DEFAULT'] ?? null,
				$extra,
				$family,
				$storageType,
			);

			$columnsByTable[$tableName][$colName] = new ColumnSchema(
				name: $colName,
				storageType: $storageType,
				rawType: $normalizedType,
				nullable: $nullable,
				hasDefault: $hasDefault,
				default: $default,
				autoIncrement: $autoIncrement,
			);
		}

		$pkByTable = [];
		$indexesGrouped = [];
		foreach ($statRows as $row) {
			$tableName = (string) $row['TABLE_NAME'];
			$indexName = (string) $row['INDEX_NAME'];
			$colName = (string) $row['COLUMN_NAME'];
			$seq = (int) ($row['SEQ_IN_INDEX'] ?? 0);

			if ($indexName === 'PRIMARY') {
				$pkByTable[$tableName][$seq] = $colName;

				continue;
			}

			$indexesGrouped[$tableName][$indexName]['unique'] = ((int) ($row['NON_UNIQUE'] ?? 1)) === 0;
			$indexesGrouped[$tableName][$indexName]['columns'][$seq] = $colName;
		}

		$fksGrouped = [];
		foreach ($fkRows as $row) {
			$tableName = (string) $row['TABLE_NAME'];
			$constraintName = (string) $row['CONSTRAINT_NAME'];
			$fksGrouped[$tableName][$constraintName]['referencedTable'] = (string) $row['REFERENCED_TABLE_NAME'];
			$fksGrouped[$tableName][$constraintName]['onDelete'] = ForeignKeyAction::fromString((string) ($row['DELETE_RULE'] ?? 'NO ACTION'));
			$fksGrouped[$tableName][$constraintName]['onUpdate'] = ForeignKeyAction::fromString((string) ($row['UPDATE_RULE'] ?? 'NO ACTION'));
			$fksGrouped[$tableName][$constraintName]['columns'][] = (string) $row['COLUMN_NAME'];
			$fksGrouped[$tableName][$constraintName]['referencedColumns'][] = (string) $row['REFERENCED_COLUMN_NAME'];
		}

		$result = [];
		foreach ($tableNames as $tableName) {
			$pk = $pkByTable[$tableName] ?? [];
			ksort($pk);
			$primaryKey = array_values($pk);

			$columns = $columnsByTable[$tableName] ?? [];
			foreach ($primaryKey as $pkCol) {
				if (isset($columns[$pkCol]) && $columns[$pkCol]->nullable) {
					$c = $columns[$pkCol];
					$columns[$pkCol] = new ColumnSchema(
						$c->name,
						$c->storageType,
						$c->rawType,
						false,
						$c->hasDefault,
						$c->default,
						$c->autoIncrement,
					);
				}
			}

			$indexes = [];
			foreach ($indexesGrouped[$tableName] ?? [] as $indexName => $info) {
				$cols = $info['columns'];
				ksort($cols);
				$colList = array_values($cols);
				if ($colList === []) {
					continue;
				}

				$autoNamed = str_starts_with($indexName, 'idx_') || str_starts_with($indexName, 'uniq_');
				$indexes[] = new IndexSchema($indexName, $colList, (bool) $info['unique'], $autoNamed);
			}

			$foreignKeys = [];
			foreach ($fksGrouped[$tableName] ?? [] as $constraintName => $fk) {
				if ($fk['columns'] === [] || count($fk['columns']) !== count($fk['referencedColumns'])) {
					continue;
				}

				$foreignKeys[] = new ForeignKeySchema(
					name: $constraintName,
					columns: $fk['columns'],
					referencedTable: $fk['referencedTable'],
					referencedColumns: $fk['referencedColumns'],
					onDelete: $fk['onDelete'],
					onUpdate: $fk['onUpdate'],
				);
			}

			$result[$tableName] = new TableSchema(
				name: $tableName,
				columns: $columns,
				primaryKey: $primaryKey,
				indexes: $indexes,
				foreignKeys: $foreignKeys,
			);
		}

		return new DatabaseSchema($result);
	}

	/**
	 * @return array{0: bool, 1: mixed}
	 */
	private function parseDefault(
		mixed $rawDefault,
		string $extra,
		DatabaseFamily $family,
		?StorageType $storageType,
	): array {
		if ($rawDefault === null) {
			return [false, null];
		}

		$value = (string) $rawDefault;
		$isGenerated = stripos($extra, 'DEFAULT_GENERATED') !== false;
		$upperClean = strtoupper(preg_replace('/\(\s*\)/', '', trim($value)) ?? trim($value));

		if ($isGenerated || in_array($upperClean, ['CURRENT_TIMESTAMP', 'CURRENT_DATE', 'CURRENT_TIME', 'NOW'], true)) {
			return TypeNormalizer::parseDefaultLiteral($value, $family, $storageType);
		}

		if ($family === DatabaseFamily::MariaDB) {
			return TypeNormalizer::parseDefaultLiteral($value, $family, $storageType);
		}

		// MySQL 8 returns literal defaults unquoted in information_schema.COLUMNS.
		if ($storageType !== null && in_array($storageType->kind, [StorageTypeKind::STRING, StorageTypeKind::TEXT, StorageTypeKind::UUID, StorageTypeKind::DATE, StorageTypeKind::DATETIME, StorageTypeKind::TIME, StorageTypeKind::JSON], true)) {
			return [true, $value];
		}

		if ($storageType?->kind === StorageTypeKind::BOOL) {
			return [true, $value === '1' || strcasecmp($value, 'true') === 0];
		}

		if (
			$storageType !== null
			&& in_array($storageType->kind, [StorageTypeKind::INT, StorageTypeKind::BIGINT], true)
			&& preg_match('/^[+-]?\d+$/', $value) === 1
		) {
			return [true, (int) $value];
		}

		if ($storageType?->kind === StorageTypeKind::FLOAT && is_numeric($value)) {
			return [true, (float) $value];
		}

		if ($storageType?->kind === StorageTypeKind::DECIMAL && is_numeric($value)) {
			return [true, $value];
		}

		return [true, $value];
	}
}
