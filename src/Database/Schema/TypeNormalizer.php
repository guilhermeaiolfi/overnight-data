<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema;

use ON\Data\Definition\Field\SqlDefault;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeKind;
use ON\Database\DatabaseFamily;
use ON\Database\Schema\StorageType as DatabaseType;
use ON\Database\Schema\StorageTypeKind as DatabaseTypeKind;
use ON\Database\Sql\Dialect\DialectInterface;

final class TypeNormalizer
{
	public static function compileType(ColumnSchema $column, DialectInterface $dialect): string
	{
		$type = $column->storageType;
		if ($type === null) {
			return (string) $column->rawType;
		}

		return $dialect->compileStorageType(new DatabaseType(
			DatabaseTypeKind::from($type->kind->value),
			$type->length,
			$type->precision,
			$type->scale,
			$type->unsigned,
		));
	}

	public static function compileNormalizedType(ColumnSchema $column, DialectInterface $dialect): string
	{
		return self::normalizeTypeString($dialect->family(), self::compileType($column, $dialect));
	}

	public static function areTypesEquivalent(ColumnSchema $left, ColumnSchema $right, ?DialectInterface $dialect = null): bool
	{
		if ($dialect === null) {
			return self::areCanonicalTypesEquivalent($left, $right);
		}

		return self::compileNormalizedType($left, $dialect) === self::compileNormalizedType($right, $dialect);
	}

	public static function areCanonicalTypesEquivalent(ColumnSchema $left, ColumnSchema $right): bool
	{
		if ($left->storageType !== null && $right->storageType !== null) {
			return $left->storageType->equals($right->storageType);
		}

		if ($left->storageType === null && $right->storageType === null) {
			$leftRaw = strtoupper(preg_replace('/\s+/', ' ', trim((string) $left->rawType)) ?? '');
			$rightRaw = strtoupper(preg_replace('/\s+/', ' ', trim((string) $right->rawType)) ?? '');

			return $leftRaw === $rightRaw;
		}

		return false;
	}

	public static function normalizeTypeString(DatabaseFamily $family, string $sqlType): string
	{
		$normalized = strtoupper(trim($sqlType));
		$normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;
		$normalized = preg_replace('/\s*\(\s*/', '(', $normalized) ?? $normalized;
		$normalized = preg_replace('/\s*\)\s*/', ') ', $normalized) ?? $normalized;
		$normalized = preg_replace('/\s*,\s*/', ', ', $normalized) ?? $normalized;
		$normalized = trim($normalized);

		return match ($family) {
			DatabaseFamily::Sqlite => self::normalizeSqliteType($normalized),
			DatabaseFamily::MySQL, DatabaseFamily::MariaDB => self::normalizeMySqlType($normalized),
			DatabaseFamily::PostgreSQL => self::normalizePostgresType($normalized),
			default => $normalized,
		};
	}

	public static function parseStorageType(DatabaseFamily $family, string $sqlType): ?StorageType
	{
		$normalized = self::normalizeTypeString($family, $sqlType);

		return match ($family) {
			DatabaseFamily::Sqlite => self::parseSqliteStorageType($normalized),
			DatabaseFamily::MySQL, DatabaseFamily::MariaDB => self::parseMySqlStorageType($normalized),
			DatabaseFamily::PostgreSQL => self::parsePostgresStorageType($normalized),
			default => null,
		};
	}

	public static function areDefaultsEquivalent(
		ColumnSchema $actual,
		ColumnSchema $desired,
		?DialectInterface $dialect = null,
	): bool {
		if (! $actual->hasDefault && ! $desired->hasDefault) {
			return true;
		}

		if ($actual->hasDefault !== $desired->hasDefault) {
			if ($dialect !== null && $actual->nullable && $desired->nullable) {
				$onlyNullDefault = ($actual->hasDefault && $actual->default === null)
					|| ($desired->hasDefault && $desired->default === null);
				if ($onlyNullDefault) {
					return true;
				}
			}

			return false;
		}

		$storageType = $desired->storageType ?? $actual->storageType;
		$left = self::normalizeDefaultValue($actual->default, $storageType);
		$right = self::normalizeDefaultValue($desired->default, $storageType);

		return $left === $right;
	}

	public static function areCanonicalDefaultsEquivalent(ColumnSchema $left, ColumnSchema $right): bool
	{
		return self::areDefaultsEquivalent($left, $right, null);
	}

	public static function isDestructiveChange(
		ColumnSchema $from,
		ColumnSchema $to,
		?DialectInterface $dialect = null,
	): bool {
		if ($from->nullable && ! $to->nullable) {
			return true;
		}

		if (self::areTypesEquivalent($from, $to, $dialect)) {
			return false;
		}

		$fromType = $from->storageType
			?? ($dialect !== null ? self::parseStorageType($dialect->family(), $from->rawType ?? '') : null);
		$toType = $to->storageType
			?? ($dialect !== null ? self::parseStorageType($dialect->family(), $to->rawType ?? '') : null);
		if ($fromType === null || $toType === null) {
			return true;
		}

		return ! self::isSafeTypeWidening($fromType, $toType);
	}

	public static function parseDefaultLiteral(?string $raw, DatabaseFamily $family, ?StorageType $type = null): array
	{
		if ($raw === null) {
			return [false, null];
		}

		$trimmed = trim($raw);
		if ($trimmed === '' || strcasecmp($trimmed, 'NULL') === 0) {
			return [true, null];
		}

		if ($family === DatabaseFamily::PostgreSQL) {
			$trimmed = preg_replace('/::[a-zA-Z_][a-zA-Z0-9_ \[\]"]*(?:\(\d+(?:\s*,\s*\d+)?\))?$/', '', $trimmed) ?? $trimmed;
			$trimmed = trim($trimmed);
			if (strcasecmp($trimmed, 'NULL') === 0) {
				return [true, null];
			}
		}

		$upper = strtoupper(preg_replace('/\s+/', ' ', $trimmed) ?? $trimmed);
		$upper = preg_replace('/\(\s*\)/', '', $upper) ?? $upper;
		if (in_array($upper, ['CURRENT_TIMESTAMP', 'NOW', 'LOCALTIMESTAMP', 'GETDATE'], true)) {
			return [true, SqlDefault::currentTimestamp()];
		}
		if (in_array($upper, ['CURRENT_DATE', 'CURDATE'], true)) {
			return [true, SqlDefault::currentDate()];
		}
		if (in_array($upper, ['CURRENT_TIME', 'CURTIME'], true)) {
			return [true, SqlDefault::currentTime()];
		}

		if (str_starts_with($trimmed, "'") && str_ends_with($trimmed, "'") && strlen($trimmed) >= 2) {
			$unquoted = str_replace("''", "'", substr($trimmed, 1, -1));
			if ($family === DatabaseFamily::Sqlite || $family === DatabaseFamily::PostgreSQL) {
				return [true, $unquoted];
			}

			return [true, $unquoted];
		}

		if ($type?->kind === StorageTypeKind::BOOL) {
			if (in_array(strtolower($trimmed), ['1', 'true', 't'], true)) {
				return [true, true];
			}
			if (in_array(strtolower($trimmed), ['0', 'false', 'f'], true)) {
				return [true, false];
			}
		}

		if (preg_match('/^[+-]?\d+$/', $trimmed) === 1) {
			if ($type?->kind === StorageTypeKind::STRING || $type?->kind === StorageTypeKind::TEXT) {
				return [true, $trimmed];
			}

			return [true, (int) $trimmed];
		}

		if (preg_match('/^[+-]?\d+\.\d+$/', $trimmed) === 1) {
			if ($type?->kind === StorageTypeKind::FLOAT) {
				return [true, (float) $trimmed];
			}

			return [true, $trimmed];
		}

		if (strtolower($trimmed) === 'true') {
			return [true, true];
		}
		if (strtolower($trimmed) === 'false') {
			return [true, false];
		}

		// Parenthesized SQL expression (e.g. SQLite (datetime('now')) or MySQL (uuid()))
		if (
			str_starts_with($trimmed, '(')
			|| str_contains($trimmed, '(')
		) {
			return [true, new SqlDefault($trimmed)];
		}

		return [true, $trimmed];
	}

	private static function normalizeSqliteType(string $type): string
	{
		$base = preg_replace('/\([^)]*\)/', '', $type) ?? $type;
		$base = trim($base);

		if ($base === 'BOOLEAN' || $base === 'BOOL' || str_contains($base, 'INT')) {
			return 'INTEGER';
		}

		if (str_contains($base, 'BLOB')) {
			return 'BLOB';
		}

		if (str_contains($base, 'REAL') || str_contains($base, 'FLOA') || str_contains($base, 'DOUB')) {
			return 'REAL';
		}

		if (
			str_contains($base, 'CHAR')
			|| str_contains($base, 'CLOB')
			|| str_contains($base, 'TEXT')
			|| in_array($base, ['DATE', 'DATETIME', 'TIME', 'TIMESTAMP', 'JSON', 'UUID'], true)
		) {
			return 'TEXT';
		}

		return $type;
	}

	private static function normalizeMySqlType(string $type): string
	{
		$unsigned = false;
		if (preg_match('/^(.*)\s+UNSIGNED$/', $type, $matches) === 1) {
			$unsigned = true;
			$type = trim($matches[1]);
		}

		if ($type === 'BOOL' || $type === 'BOOLEAN' || $type === 'TINYINT(1)') {
			return 'TINYINT(1)';
		}

		$type = preg_replace('/^(TINYINT|SMALLINT|MEDIUMINT|INT|INTEGER|BIGINT)\(\d+\)$/', '$1', $type) ?? $type;
		if ($type === 'INTEGER') {
			$type = 'INT';
		} elseif ($type === 'DOUBLE PRECISION') {
			$type = 'DOUBLE';
		} elseif ($type === 'VARCHAR') {
			$type = 'VARCHAR(255)';
		} elseif (preg_match('/^CHARACTER VARYING\((\d+)\)$/', $type, $matches) === 1) {
			$type = 'VARCHAR(' . $matches[1] . ')';
		} elseif (preg_match('/^(DECIMAL|NUMERIC)\((\d+)\)$/', $type, $matches) === 1) {
			$type = 'DECIMAL(' . $matches[2] . ', 0)';
		} elseif (preg_match('/^NUMERIC\((\d+), (\d+)\)$/', $type, $matches) === 1) {
			$type = 'DECIMAL(' . $matches[1] . ', ' . $matches[2] . ')';
		} elseif ($type === 'NUMERIC' || $type === 'DECIMAL') {
			$type = 'DECIMAL(10, 2)';
		}

		return $unsigned ? $type . ' UNSIGNED' : $type;
	}

	private static function normalizePostgresType(string $type): string
	{
		$type = preg_replace('/\s+WITHOUT TIME ZONE$/', '', $type) ?? $type;
		$type = str_replace('TIMESTAMP WITH TIME ZONE', 'TIMESTAMPTZ', $type);
		$type = str_replace('TIME WITH TIME ZONE', 'TIMETZ', $type);

		return match (true) {
			$type === 'INT4', $type === 'INT', $type === 'SERIAL' => 'INTEGER',
			$type === 'INT8', $type === 'BIGSERIAL' => 'BIGINT',
			$type === 'INT2', $type === 'SMALLSERIAL' => 'SMALLINT',
			$type === 'FLOAT8' => 'DOUBLE PRECISION',
			$type === 'FLOAT4' => 'REAL',
			$type === 'BOOL' => 'BOOLEAN',
			$type === 'CHARACTER VARYING' => 'TEXT',
			preg_match('/^CHARACTER VARYING\((\d+)\)$/', $type, $m) === 1 => 'VARCHAR(' . $m[1] . ')',
			$type === 'DECIMAL' => 'NUMERIC',
			preg_match('/^DECIMAL\((\d+)\)$/', $type, $m) === 1 => 'NUMERIC(' . $m[1] . ')',
			preg_match('/^DECIMAL\((\d+), (\d+)\)$/', $type, $m) === 1 => 'NUMERIC(' . $m[1] . ', ' . $m[2] . ')',
			default => $type,
		};
	}

	private static function parseSqliteStorageType(string $type): ?StorageType
	{
		return match ($type) {
			'INTEGER' => StorageType::int(),
			'REAL' => StorageType::float(),
			'TEXT' => StorageType::text(),
			'BLOB' => StorageType::binary(),
			default => null,
		};
	}

	private static function parseMySqlStorageType(string $type): ?StorageType
	{
		$unsigned = false;
		if (str_ends_with($type, ' UNSIGNED')) {
			$unsigned = true;
			$type = substr($type, 0, -9);
		}

		return match (true) {
			$type === 'INT' => StorageType::int($unsigned),
			$type === 'BIGINT' => StorageType::bigint($unsigned),
			$type === 'DOUBLE' => StorageType::float($unsigned),
			$type === 'TINYINT(1)' => StorageType::bool(),
			preg_match('/^DECIMAL\((\d+), (\d+)\)$/', $type, $m) === 1 => StorageType::decimal((int) $m[1], (int) $m[2], $unsigned),
			$type === 'CHAR(36)' => StorageType::uuid(),
			preg_match('/^VARCHAR\((\d+)\)$/', $type, $m) === 1 => StorageType::string((int) $m[1]),
			$type === 'TEXT' => StorageType::text(),
			$type === 'BLOB' => StorageType::binary(),
			preg_match('/^VARBINARY\((\d+)\)$/', $type, $m) === 1 => StorageType::binary((int) $m[1]),
			$type === 'DATE' => StorageType::date(),
			$type === 'DATETIME' => StorageType::datetime(),
			preg_match('/^DATETIME\((\d+)\)$/', $type, $m) === 1 => StorageType::datetime((int) $m[1]),
			$type === 'TIME' => StorageType::time(),
			preg_match('/^TIME\((\d+)\)$/', $type, $m) === 1 => StorageType::time((int) $m[1]),
			$type === 'JSON' => StorageType::json(),
			default => null,
		};
	}

	private static function parsePostgresStorageType(string $type): ?StorageType
	{
		return match (true) {
			$type === 'INTEGER' => StorageType::int(),
			$type === 'BIGINT' => StorageType::bigint(),
			$type === 'DOUBLE PRECISION' => StorageType::float(),
			$type === 'NUMERIC' => StorageType::decimal(),
			preg_match('/^NUMERIC\((\d+)\)$/', $type, $m) === 1 => StorageType::decimal((int) $m[1]),
			preg_match('/^NUMERIC\((\d+), (\d+)\)$/', $type, $m) === 1 => StorageType::decimal((int) $m[1], (int) $m[2]),
			$type === 'BOOLEAN' => StorageType::bool(),
			preg_match('/^VARCHAR\((\d+)\)$/', $type, $m) === 1 => StorageType::string((int) $m[1]),
			$type === 'TEXT' => StorageType::text(),
			$type === 'BYTEA' => StorageType::binary(),
			$type === 'DATE' => StorageType::date(),
			$type === 'TIMESTAMP' => StorageType::datetime(),
			preg_match('/^TIMESTAMP\((\d+)\)$/', $type, $m) === 1 => StorageType::datetime((int) $m[1]),
			$type === 'TIME' => StorageType::time(),
			preg_match('/^TIME\((\d+)\)$/', $type, $m) === 1 => StorageType::time((int) $m[1]),
			$type === 'JSONB' => StorageType::json(),
			$type === 'UUID' => StorageType::uuid(),
			default => null,
		};
	}

	private static function isSafeTypeWidening(StorageType $from, StorageType $to): bool
	{
		if ($from->kind === StorageTypeKind::INT && $to->kind === StorageTypeKind::BIGINT && $from->unsigned === $to->unsigned) {
			return true;
		}

		if ($from->kind === StorageTypeKind::STRING && $to->kind === StorageTypeKind::TEXT) {
			return true;
		}

		if ($from->kind === StorageTypeKind::STRING && $to->kind === StorageTypeKind::STRING) {
			if ($to->length === null) {
				return true;
			}

			return $from->length !== null && $to->length >= $from->length;
		}

		if ($from->kind === StorageTypeKind::BINARY && $to->kind === StorageTypeKind::BINARY) {
			if ($to->length === null) {
				return true;
			}

			return $from->length !== null && $to->length >= $from->length;
		}

		if ($from->kind === StorageTypeKind::DECIMAL && $to->kind === StorageTypeKind::DECIMAL && $from->unsigned === $to->unsigned) {
			if ($to->precision === null) {
				return $from->precision === null;
			}
			if ($from->precision === null) {
				return false;
			}

			$fromScale = $from->scale ?? 0;
			$toScale = $to->scale ?? 0;
			$fromIntDigits = $from->precision - $fromScale;
			$toIntDigits = $to->precision - $toScale;

			return $toIntDigits >= $fromIntDigits && $toScale >= $fromScale;
		}

		return false;
	}

	private static function normalizeDefaultValue(
		mixed $value,
		?StorageType $storageType,
	): string {
		if ($value === null) {
			return 'NULL';
		}

		if ($value instanceof SqlDefault) {
			$expr = strtoupper(preg_replace('/\s+/', ' ', trim($value->expression)) ?? trim($value->expression));
			$expr = preg_replace('/\(\s*\)/', '', $expr) ?? $expr;
			if ($expr === 'NOW') {
				$expr = 'CURRENT_TIMESTAMP';
			}

			return 'SQL:' . $expr;
		}

		if ($storageType?->kind === StorageTypeKind::BOOL || is_bool($value)) {
			if ($value === true || $value === 1 || $value === '1' || (is_string($value) && strcasecmp($value, 'true') === 0)) {
				return 'BOOL:1';
			}
			if ($value === false || $value === 0 || $value === '0' || (is_string($value) && strcasecmp($value, 'false') === 0)) {
				return 'BOOL:0';
			}
		}

		if (is_int($value) || is_float($value)) {
			return 'NUM:' . self::normalizeNumber((string) $value);
		}

		if (is_string($value)) {
			if (
				$storageType !== null
				&& in_array($storageType->kind, [StorageTypeKind::INT, StorageTypeKind::BIGINT, StorageTypeKind::FLOAT, StorageTypeKind::DECIMAL], true)
				&& is_numeric($value)
			) {
				return 'NUM:' . self::normalizeNumber($value);
			}

			return 'STR:' . $value;
		}

		return 'OTHER:' . get_debug_type($value);
	}

	private static function normalizeNumber(string $numeric): string
	{
		$numeric = trim($numeric);
		if (! str_contains($numeric, '.')) {
			$stripped = ltrim($numeric, '+');

			return $stripped === '' ? '0' : $stripped;
		}

		$trimmed = rtrim(rtrim($numeric, '0'), '.');

		return $trimmed === '' || $trimmed === '-0' ? '0' : ltrim($trimmed, '+');
	}
}
