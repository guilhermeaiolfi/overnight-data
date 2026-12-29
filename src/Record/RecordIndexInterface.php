<?php

declare(strict_types=1);

namespace ON\Data\Record;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationSchema;

/** Read-only navigation over confirmed logical fields. */
interface RecordIndexInterface
{
	/** @return array{members: list<Record>, coverage: RelationCoverage} */
	public function follow(Record $source, RelationSchema $link): array;

	/**
	 * @param list<RelationSchema> $links Ordered structural steps. An empty path has unknown coverage.
	 * @return array{members: list<Record>, coverage: RelationCoverage}
	 */
	public function followPath(Record $owner, array $links): array;

	/**
	 * @param list<string> $fields
	 * @param list<int|string> $values
	 */
	public function findUnique(CollectionInterface $collection, array $fields, array $values): ?Record;

	/**
	 * @param list<string> $fields
	 * @param list<int|string> $values
	 * @return list<Record> Matches in collection insertion order, independent of query ordering.
	 */
	public function findBy(CollectionInterface $collection, array $fields, array $values): array;

	/**
	 * @param list<string> $fields
	 * @param list<int|string> $values
	 */
	public function coverage(CollectionInterface $collection, array $fields, array $values): RelationCoverage;
}
