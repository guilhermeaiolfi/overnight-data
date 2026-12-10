<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Introspector;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Schema\ColumnSchema;
use ON\Data\Database\Schema\DatabaseSchema;
use ON\Data\Database\Schema\ForeignKeySchema;
use ON\Data\Database\Schema\IndexSchema;
use ON\Data\Database\Schema\SchemaNaming;
use ON\Data\Database\Schema\TableSchema;
use ON\Data\Database\Schema\TypeNormalizer;
use ON\Data\Definition\Relation\ForeignKeyAction;

final class SqliteSchemaIntrospector implements SchemaIntrospectorInterface
{
	public function introspect(ConnectionInterface $connection, ?array $tables = null): DatabaseSchema
	{
		if ($tables === []) {
			return new DatabaseSchema();
		}

		$tableRows = $connection->fetchAll(
			"SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name",
		);

		$tableFilter = $tables !== null ? array_flip($tables) : null;
		$introspected = [];

		foreach ($tableRows as $tableRow) {
			$tableName = (string) ($tableRow['name'] ?? '');
			if ($tableName === '') {
				continue;
			}
			if ($tableFilter !== null && ! isset($tableFilter[$tableName])) {
				continue;
			}

			$createSql = (string) ($tableRow['sql'] ?? '');
			$introspected[$tableName] = $this->introspectTable($connection, $tableName, $createSql);
		}

		return new DatabaseSchema($introspected);
	}

	private function introspectTable(ConnectionInterface $connection, string $tableName, string $createSql): TableSchema
	{
		$quotedTable = $this->quoteIdentifier($tableName);
		$columnRows = $connection->fetchAll("PRAGMA table_info({$quotedTable})");

		$pkByOrder = [];
		foreach ($columnRows as $row) {
			$pkOrder = (int) ($row['pk'] ?? 0);
			if ($pkOrder > 0) {
				$pkByOrder[$pkOrder] = (string) $row['name'];
			}
		}
		ksort($pkByOrder);
		$primaryKey = array_values($pkByOrder);
		$singlePk = count($primaryKey) === 1;
		$sanitizedSql = preg_replace(["/'(?:''|[^'])*'/", '/"(?:""|[^"])*"/'], '', $createSql) ?? $createSql;
		$hasAutoincrementKeyword = preg_match(
			'/\bPRIMARY\s+KEY(?:\s+(?:ASC|DESC))?(?:\s+ON\s+CONFLICT\s+\w+)?\s+AUTOINCREMENT\b/i',
			$sanitizedSql,
		) === 1;

		$columns = [];
		foreach ($columnRows as $row) {
			$colName = (string) $row['name'];
			$pkOrder = (int) ($row['pk'] ?? 0);
			$rawType = trim((string) ($row['type'] ?? ''));
			if ($rawType === '') {
				$rawType = 'BLOB';
			}

			$normalizedType = TypeNormalizer::normalizeTypeString(DatabaseFamily::Sqlite, $rawType);
			$storageType = TypeNormalizer::parseStorageType(DatabaseFamily::Sqlite, $normalizedType);

			$rawDefault = $row['dflt_value'] ?? null;
			[$hasDefault, $default] = TypeNormalizer::parseDefaultLiteral(
				$rawDefault === null ? null : (string) $rawDefault,
				DatabaseFamily::Sqlite,
				$storageType,
			);

			$autoIncrement = $singlePk && $pkOrder === 1 && $hasAutoincrementKeyword;
			$nullable = $pkOrder === 0 && ! ((bool) ($row['notnull'] ?? false));

			$columns[$colName] = new ColumnSchema(
				name: $colName,
				storageType: $storageType,
				rawType: $normalizedType,
				nullable: $nullable,
				hasDefault: $hasDefault,
				default: $default,
				autoIncrement: $autoIncrement,
			);
		}

		$indexes = $this->introspectIndexes($connection, $quotedTable);
		$foreignKeys = $this->introspectForeignKeys($connection, $tableName, $quotedTable);

		return new TableSchema(
			name: $tableName,
			columns: $columns,
			primaryKey: $primaryKey,
			indexes: $indexes,
			foreignKeys: $foreignKeys,
		);
	}

	/**
	 * @return list<IndexSchema>
	 */
	private function introspectIndexes(ConnectionInterface $connection, string $quotedTable): array
	{
		$indexList = $connection->fetchAll("PRAGMA index_list({$quotedTable})");
		$indexes = [];

		foreach ($indexList as $idxRow) {
			$origin = (string) ($idxRow['origin'] ?? '');
			if ($origin === 'pk') {
				continue;
			}

			$indexName = (string) ($idxRow['name'] ?? '');
			if ($indexName === '') {
				continue;
			}

			$quotedIndex = $this->quoteIdentifier($indexName);
			$infoRows = $connection->fetchAll("PRAGMA index_info({$quotedIndex})");
			usort($infoRows, static fn (array $a, array $b): int => ((int) ($a['seqno'] ?? 0)) <=> ((int) ($b['seqno'] ?? 0)));

			$columns = [];
			foreach ($infoRows as $info) {
				$col = $info['name'] ?? null;
				if (is_string($col) && $col !== '') {
					$columns[] = $col;
				}
			}

			if ($columns === []) {
				continue;
			}

			$autoNamed = str_starts_with($indexName, 'sqlite_autoindex_')
				|| str_starts_with($indexName, 'idx_')
				|| str_starts_with($indexName, 'uniq_');

			$indexes[] = new IndexSchema(
				name: $indexName,
				columns: $columns,
				unique: (bool) ($idxRow['unique'] ?? false),
				autoNamed: $autoNamed,
			);
		}

		return $indexes;
	}

	/**
	 * @return list<ForeignKeySchema>
	 */
	private function introspectForeignKeys(
		ConnectionInterface $connection,
		string $tableName,
		string $quotedTable,
	): array {
		$fkRows = $connection->fetchAll("PRAGMA foreign_key_list({$quotedTable})");
		if ($fkRows === []) {
			return [];
		}

		/** @var array<int, list<array<string, mixed>>> $grouped */
		$grouped = [];
		foreach ($fkRows as $row) {
			$id = (int) ($row['id'] ?? 0);
			$grouped[$id][] = $row;
		}
		ksort($grouped);

		$foreignKeys = [];
		foreach ($grouped as $rows) {
			usort($rows, static fn (array $a, array $b): int => ((int) ($a['seq'] ?? 0)) <=> ((int) ($b['seq'] ?? 0)));

			$columns = [];
			$referencedColumns = [];
			$referencedTable = (string) ($rows[0]['table'] ?? '');
			$onDelete = ForeignKeyAction::fromString((string) ($rows[0]['on_delete'] ?? 'NO ACTION'));
			$onUpdate = ForeignKeyAction::fromString((string) ($rows[0]['on_update'] ?? 'NO ACTION'));

			foreach ($rows as $row) {
				$from = (string) ($row['from'] ?? '');
				$to = (string) ($row['to'] ?? $from);
				if ($from !== '' && $to !== '') {
					$columns[] = $from;
					$referencedColumns[] = $to;
				}
			}

			if ($columns === [] || $referencedTable === '' || count($columns) !== count($referencedColumns)) {
				continue;
			}

			$foreignKeys[] = new ForeignKeySchema(
				name: SchemaNaming::foreignKeyName($tableName, $columns),
				columns: $columns,
				referencedTable: $referencedTable,
				referencedColumns: $referencedColumns,
				onDelete: $onDelete,
				onUpdate: $onUpdate,
			);
		}

		return $foreignKeys;
	}

	private function quoteIdentifier(string $identifier): string
	{
		return '"' . str_replace('"', '""', $identifier) . '"';
	}
}
