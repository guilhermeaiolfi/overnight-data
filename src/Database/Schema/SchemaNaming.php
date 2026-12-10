<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema;

final class SchemaNaming
{
	private const MAX_IDENTIFIER_LENGTH = 63;

	/**
	 * @param non-empty-list<string> $columns
	 */
	public static function indexName(string $table, array $columns, bool $unique = false): string
	{
		$prefix = $unique ? 'uniq_' : 'idx_';

		return self::truncateIdentifier($prefix . self::sanitizeTable($table) . '_' . implode('_', $columns));
	}

	/**
	 * @param non-empty-list<string> $columns
	 */
	public static function foreignKeyName(string $table, array $columns): string
	{
		return self::truncateIdentifier('fk_' . self::sanitizeTable($table) . '_' . implode('_', $columns));
	}

	public static function qualifyTable(string $table, string $prefix): string
	{
		if ($prefix === '') {
			return $table;
		}

		if (! str_contains($table, '.')) {
			return $prefix . $table;
		}

		$parts = explode('.', $table);
		$last = array_key_last($parts);
		$parts[$last] = $prefix . $parts[$last];

		return implode('.', $parts);
	}

	public static function truncateIdentifier(string $identifier): string
	{
		if (strlen($identifier) <= self::MAX_IDENTIFIER_LENGTH) {
			return $identifier;
		}

		return substr($identifier, 0, 54) . '_' . substr(sha1($identifier), 0, 8);
	}

	private static function sanitizeTable(string $table): string
	{
		return str_replace('.', '_', $table);
	}
}
