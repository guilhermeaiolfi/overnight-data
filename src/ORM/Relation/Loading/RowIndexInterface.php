<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Loading;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Record\Record;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;

/**
 * Pure read-only index abstraction (Query layer — ZERO dependency on ORM Record/Session).
 *
 * @template TRow
 */
interface RowIndexInterface
{
	/**
	 * Reads all requested columns from $row, preserving explicit nulls.
	 * Returns null if ANY requested column is omitted (omitted !== null).
	 *
	 * @param TRow $row
	 * @param list<string> $columns
	 * @return array<string, mixed>|null
	 */
	public function read(mixed $row, array $columns): ?array;

	/**
	 * @param list<string> $columns
	 * @param list<int|string> $values
	 * @return TRow|null
	 */
	public function findUnique(CollectionInterface $collection, array $columns, array $values): mixed;

	/**
	 * @param list<string> $columns
	 * @param list<int|string> $values
	 * @return list<TRow>
	 */
	public function findBy(CollectionInterface $collection, array $columns, array $values): array;

	/**
	 * @param list<string> $columns
	 * @param list<int|string> $values
	 */
	public function coverage(CollectionInterface $collection, array $columns, array $values): RelationCoverage;
}
