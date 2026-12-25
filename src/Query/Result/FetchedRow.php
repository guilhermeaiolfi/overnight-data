<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RepresentationSchema;
use RuntimeException;

/**
 * Canonical values for one result item, captured before object mapping.
 * Source keys match the item's schema. Children follow the public relation order.
 */
final readonly class FetchedRow
{
	/**
	 * @param array<int|string, array<string, mixed>> $sources Logical fields by structural source key.
	 * @param array<string, self|list<self>|null> $relations
	 */
	public function __construct(
		public array $sources,
		public array $relations = [],
	) {
	}

	/**
	 * Direct executor results use selection aliases and need no relation assembly.
	 * @param array<string, mixed> $row
	 */
	public static function fromFlat(RepresentationSchema $schema, array $row): self
	{
		$sources = [];
		foreach ($schema->getSources() as $source) {
			foreach ($source->getFields() as $field) {
				$path = $field->getPath();
				if (array_key_exists($path, $row)) {
					self::capture($sources, $field, $row[$path]);
				}
			}
		}

		return new self($sources);
	}

	/** @internal Keep a single value even when several output paths select the same field. */
	public static function capture(array &$sources, FieldNode $field, mixed $value): void
	{
		$key = $field->getSourcePathKey();
		$name = $field->getFieldName();
		if (isset($sources[$key]) && array_key_exists($name, $sources[$key])) {
			$previous = $sources[$key][$name];
			if ($previous !== $value && ! (is_object($previous) && is_object($value) && $previous == $value)) {
				throw new RuntimeException("Projection aliases disagree on field '{$name}' of '{$field->getCollectionName()}'.");
			}
		}
		$sources[$key][$name] = $value;
	}
}
