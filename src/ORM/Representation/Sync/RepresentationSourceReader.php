<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

use ON\Data\Key;
use ON\Data\ORM\Exception\StateException;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSource;

/**
 * Reads field paths and resolves aliases and primary keys within one source.
 */
final class RepresentationSourceReader
{
	/**
	 * @param array<string, mixed> $valuesByPath
	 * @return array<string, mixed>
	 */
	public static function agreedValues(RepresentationSource $source, array $valuesByPath): array
	{
		$writable = [];
		$writablePaths = [];
		$readOnly = [];
		$readOnlyPaths = [];

		foreach ($source->getFields() as $fieldSchema) {
			$path = $fieldSchema->getPath();
			if (! array_key_exists($path, $valuesByPath)) {
				continue;
			}

			$value = $valuesByPath[$path];
			if ($fieldSchema->isWritable()) {
				self::assignPresentAlias(
					$source,
					$writable,
					$writablePaths,
					$fieldSchema,
					$value,
				);

				continue;
			}

			self::assignPresentAlias(
				$source,
				$readOnly,
				$readOnlyPaths,
				$fieldSchema,
				$value,
			);
		}

		return $writable + array_diff_key($readOnly, $writable);
	}

	/** @param array<string, mixed> $row */
	public static function keyFromRow(RepresentationSource $source, array $row): ?Key
	{
		$values = self::primaryKeyValues($source, static fn (string $path): mixed => $row[$path] ?? null);
		$collection = $source->getCollection();

		return count($values) === count($collection->getPrimaryKey()) ? $collection->getKey($values) : null;
	}

	/**
	 * @param callable(string): mixed $read
	 * @return array<string, mixed>
	 */
	private static function primaryKeyValues(RepresentationSource $source, callable $read): array
	{
		$values = [];
		$primaryKey = $source->getCollection()->getPrimaryKey();
		foreach ($source->getPrimaryKeyPaths() as $index => $path) {
			if ($path !== null && ($value = $read($path)) !== null) {
				$values[$primaryKey[$index]] = $value;
			}
		}

		return $values;
	}

	/** @param array<string, mixed> $valuesByPath */
	public static function resolveKey(RepresentationSource $source, array $valuesByPath, ?Key $identity): ?Key
	{
		$collection = $source->getCollection();
		$primaryKey = $collection->getPrimaryKey();
		$values = self::primaryKeyValues($source, static fn (string $path): mixed => $valuesByPath[$path] ?? null);

		if ($identity !== null && ($conflict = $identity->conflictingIdentityField($values)) !== null) {
			throw new StateException(sprintf(
				"Cannot bind projection source for collection '%s' because intent identity field '%s' disagrees with the representation.",
				$collection->getName(),
				$conflict,
			));
		}

		return $identity ?? (count($values) === count($primaryKey) ? $collection->getKey($values) : null);
	}

	/**
	 * @param array<string, mixed> $values
	 * @param array<string, string> $paths
	 */
	private static function assignPresentAlias(
		RepresentationSource $source,
		array &$values,
		array &$paths,
		RepresentationFieldSchema $fieldSchema,
		mixed $value,
	): void {
		$fieldName = $fieldSchema->getFieldName();
		if (array_key_exists($fieldName, $values) && $values[$fieldName] !== $value) {
			throw new StateException(sprintf(
				"Cannot bind projection source for collection '%s' because paths '%s' and '%s' disagree on field '%s'.",
				$source->getCollection()->getName(),
				$paths[$fieldName],
				$fieldSchema->getPath(),
				$fieldName,
			));
		}

		$values[$fieldName] = $value;
		$paths[$fieldName] = $fieldSchema->getPath();
	}
}
