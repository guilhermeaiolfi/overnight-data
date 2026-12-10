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

final class PostgresSchemaIntrospector implements SchemaIntrospectorInterface
{
	public function introspect(ConnectionInterface $connection, ?array $tables = null): DatabaseSchema
	{
		if ($tables === []) {
			return new DatabaseSchema();
		}

		$schemaRow = $connection->fetchOne('SELECT current_schema() AS schema_name');
		$defaultSchema = is_string($schemaRow['schema_name'] ?? null) && $schemaRow['schema_name'] !== ''
			? $schemaRow['schema_name']
			: 'public';

		$targetsBySchema = [];
		$canonicalNameMap = [];
		if ($tables !== null) {
			foreach ($tables as $entry) {
				if (str_contains($entry, '.')) {
					[$schema, $table] = explode('.', $entry, 2);
				} else {
					$schema = $defaultSchema;
					$table = $entry;
				}
				$targetsBySchema[$schema][] = $table;
				$canonicalNameMap[$schema . '.' . $table] = $entry;
			}
		}

		$schemas = $targetsBySchema !== [] ? array_keys($targetsBySchema) : [$defaultSchema];
		$schemaPlaceholders = implode(', ', array_fill(0, count($schemas), '?'));

		$tableRows = $connection->fetchAll(
			"SELECT c.oid AS table_oid, n.nspname AS table_schema, c.relname AS table_name
			 FROM pg_catalog.pg_class c
			 INNER JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
			 WHERE c.relkind IN ('r', 'p')
			   AND n.nspname IN ({$schemaPlaceholders})
			 ORDER BY n.nspname, c.relname",
			$schemas,
		);

		$matchedTables = [];
		foreach ($tableRows as $row) {
			$schema = (string) $row['table_schema'];
			$table = (string) $row['table_name'];
			if ($targetsBySchema !== [] && ! in_array($table, $targetsBySchema[$schema] ?? [], true)) {
				continue;
			}

			$canonical = $canonicalNameMap[$schema . '.' . $table]
				?? ($schema === $defaultSchema ? $table : $schema . '.' . $table);

			$matchedTables[(int) $row['table_oid']] = [
				'canonical' => $canonical,
				'schema' => $schema,
				'table' => $table,
			];
		}

		if ($matchedTables === []) {
			return new DatabaseSchema();
		}

		$oidList = array_keys($matchedTables);
		$oidPlaceholders = implode(', ', array_fill(0, count($oidList), '?'));

		$columnRows = $connection->fetchAll(
			"SELECT a.attrelid AS table_oid,
			        a.attname AS column_name,
			        pg_catalog.format_type(a.atttypid, a.atttypmod) AS formatted_type,
			        NOT a.attnotnull AS is_nullable,
			        a.attidentity AS attidentity,
			        pg_catalog.pg_get_expr(d.adbin, d.adrelid) AS column_default
			 FROM pg_catalog.pg_attribute a
			 LEFT JOIN pg_catalog.pg_attrdef d
			   ON d.adrelid = a.attrelid AND d.adnum = a.attnum
			 WHERE a.attrelid IN ({$oidPlaceholders})
			   AND a.attnum > 0
			   AND NOT a.attisdropped
			 ORDER BY a.attrelid, a.attnum",
			$oidList,
		);

		$indexRows = $connection->fetchAll(
			"SELECT i.indrelid AS table_oid,
			        ic.relname AS index_name,
			        i.indisprimary AS is_primary,
			        i.indisunique AS is_unique,
			        a.attname AS column_name,
			        k.ordinality AS seq
			 FROM pg_catalog.pg_index i
			 INNER JOIN pg_catalog.pg_class ic ON ic.oid = i.indexrelid
			 CROSS JOIN LATERAL unnest(i.indkey) WITH ORDINALITY AS k(attnum, ordinality)
			 INNER JOIN pg_catalog.pg_attribute a
			   ON a.attrelid = i.indrelid AND a.attnum = k.attnum
			 WHERE i.indrelid IN ({$oidPlaceholders})
			   AND k.attnum > 0
			 ORDER BY i.indrelid, ic.relname, k.ordinality",
			$oidList,
		);

		$fkRows = $connection->fetchAll(
			"SELECT c.conrelid AS table_oid,
			        c.conname AS constraint_name,
			        rn.nspname AS referenced_schema,
			        rc.relname AS referenced_table,
			        c.confdeltype AS delete_rule,
			        c.confupdtype AS update_rule,
			        la.attname AS column_name,
			        fa.attname AS referenced_column,
			        lk.ordinality AS seq
			 FROM pg_catalog.pg_constraint c
			 INNER JOIN pg_catalog.pg_class rc ON rc.oid = c.confrelid
			 INNER JOIN pg_catalog.pg_namespace rn ON rn.oid = rc.relnamespace
			 CROSS JOIN LATERAL unnest(c.conkey) WITH ORDINALITY AS lk(attnum, ordinality)
			 CROSS JOIN LATERAL unnest(c.confkey) WITH ORDINALITY AS fk(attnum, ordinality)
			 INNER JOIN pg_catalog.pg_attribute la
			   ON la.attrelid = c.conrelid AND la.attnum = lk.attnum
			 INNER JOIN pg_catalog.pg_attribute fa
			   ON fa.attrelid = c.confrelid AND fa.attnum = fk.attnum
			 WHERE c.contype = 'f'
			   AND lk.ordinality = fk.ordinality
			   AND c.conrelid IN ({$oidPlaceholders})
			 ORDER BY c.conrelid, c.conname, lk.ordinality",
			$oidList,
		);

		$pkConstraintRows = $connection->fetchAll(
			"SELECT pk.conrelid AS table_oid, pk.conname AS constraint_name
			 FROM pg_catalog.pg_constraint pk
			 WHERE pk.contype = 'p'
			   AND pk.conrelid IN ({$oidPlaceholders})",
			$oidList,
		);
		$pkConstraintNames = [];
		foreach ($pkConstraintRows as $pkRow) {
			$pkConstraintNames[(int) $pkRow['table_oid']] = (string) $pkRow['constraint_name'];
		}

		$columnsByOid = [];
		foreach ($columnRows as $row) {
			$oid = (int) $row['table_oid'];
			$colName = (string) $row['column_name'];
			$rawType = (string) ($row['formatted_type'] ?? '');
			$normalizedType = TypeNormalizer::normalizeTypeString(DatabaseFamily::PostgreSQL, $rawType);
			$storageType = TypeNormalizer::parseStorageType(DatabaseFamily::PostgreSQL, $normalizedType);
			$nullable = (bool) ($row['is_nullable'] ?? false);

			$attIdentity = (string) ($row['attidentity'] ?? '');
			$rawDefault = $row['column_default'] ?? null;
			$isNextval = is_string($rawDefault) && preg_match('/^nextval\(/i', trim($rawDefault)) === 1;
			$autoIncrement = $attIdentity === 'a' || $attIdentity === 'd' || $isNextval;

			if ($isNextval) {
				$hasDefault = false;
				$default = null;
			} else {
				[$hasDefault, $default] = TypeNormalizer::parseDefaultLiteral(
					$rawDefault === null ? null : (string) $rawDefault,
					DatabaseFamily::PostgreSQL,
					$storageType,
				);
			}

			$columnsByOid[$oid][$colName] = new ColumnSchema(
				name: $colName,
				storageType: $storageType,
				rawType: $normalizedType,
				nullable: $nullable,
				hasDefault: $hasDefault,
				default: $default,
				autoIncrement: $autoIncrement,
			);
		}

		$pkByOid = [];
		$indexesGrouped = [];
		foreach ($indexRows as $row) {
			$oid = (int) $row['table_oid'];
			$seq = (int) $row['seq'];
			$colName = (string) $row['column_name'];

			if ((bool) ($row['is_primary'] ?? false)) {
				$pkByOid[$oid][$seq] = $colName;

				continue;
			}

			$indexName = (string) $row['index_name'];
			$indexesGrouped[$oid][$indexName]['unique'] = (bool) ($row['is_unique'] ?? false);
			$indexesGrouped[$oid][$indexName]['columns'][$seq] = $colName;
		}

		$fksGrouped = [];
		foreach ($fkRows as $row) {
			$oid = (int) $row['table_oid'];
			$constraintName = (string) $row['constraint_name'];
			$refSchema = (string) $row['referenced_schema'];
			$refTable = (string) $row['referenced_table'];
			$refCanonical = $canonicalNameMap[$refSchema . '.' . $refTable]
				?? ($refSchema === $defaultSchema ? $refTable : $refSchema . '.' . $refTable);

			$fksGrouped[$oid][$constraintName]['referencedTable'] = $refCanonical;
			$fksGrouped[$oid][$constraintName]['onDelete'] = self::mapAction((string) ($row['delete_rule'] ?? 'a'));
			$fksGrouped[$oid][$constraintName]['onUpdate'] = self::mapAction((string) ($row['update_rule'] ?? 'a'));
			$fksGrouped[$oid][$constraintName]['columns'][(int) $row['seq']] = (string) $row['column_name'];
			$fksGrouped[$oid][$constraintName]['referencedColumns'][(int) $row['seq']] = (string) $row['referenced_column'];
		}

		$tablesResult = [];
		foreach ($matchedTables as $oid => $meta) {
			$pk = $pkByOid[$oid] ?? [];
			ksort($pk);
			$primaryKey = array_values($pk);

			$columns = $columnsByOid[$oid] ?? [];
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
			foreach ($indexesGrouped[$oid] ?? [] as $indexName => $info) {
				$cols = $info['columns'];
				ksort($cols);
				$colList = array_values($cols);
				if ($colList === []) {
					continue;
				}

				$autoNamed = str_starts_with($indexName, 'idx_')
					|| str_starts_with($indexName, 'uniq_')
					|| str_ends_with($indexName, '_key');

				$indexes[] = new IndexSchema($indexName, $colList, (bool) $info['unique'], $autoNamed);
			}

			$foreignKeys = [];
			foreach ($fksGrouped[$oid] ?? [] as $constraintName => $fk) {
				$cols = $fk['columns'];
				$refCols = $fk['referencedColumns'];
				ksort($cols);
				ksort($refCols);
				$colList = array_values($cols);
				$refColList = array_values($refCols);
				if ($colList === [] || count($colList) !== count($refColList)) {
					continue;
				}

				$foreignKeys[] = new ForeignKeySchema(
					name: $constraintName,
					columns: $colList,
					referencedTable: $fk['referencedTable'],
					referencedColumns: $refColList,
					onDelete: $fk['onDelete'],
					onUpdate: $fk['onUpdate'],
				);
			}

			$tablesResult[$meta['canonical']] = new TableSchema(
				name: $meta['canonical'],
				columns: $columns,
				primaryKey: $primaryKey,
				indexes: $indexes,
				foreignKeys: $foreignKeys,
				primaryKeyConstraintName: $pkConstraintNames[$oid] ?? null,
			);
		}

		return new DatabaseSchema($tablesResult);
	}

	private static function mapAction(string $code): ForeignKeyAction
	{
		return match (strtolower($code)) {
			'r' => ForeignKeyAction::RESTRICT,
			'c' => ForeignKeyAction::CASCADE,
			'n' => ForeignKeyAction::SET_NULL,
			'd' => ForeignKeyAction::SET_DEFAULT,
			default => ForeignKeyAction::NO_ACTION,
		};
	}
}
