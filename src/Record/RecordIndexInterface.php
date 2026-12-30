<?php

declare(strict_types=1);

namespace ON\Data\Record;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Key;

/** Read-only navigation over confirmed logical fields. */
interface RecordIndexInterface
{
	public function isDeleted(Record $record): bool;

	public function find(Key $key): ?Record;

	/** @param array<string, mixed> $values */
	public function findUnique(CollectionInterface $collection, array $values): ?Record;

	public function query(CollectionInterface|RecordSlice $target): RecordQuery;

	/** @return array{members: list<Record>, coverage: RelationCoverage} */
	public function follow(Record $source, RelationSchema $link): array;

	/**
	 * @param list<RelationSchema> $links Ordered structural steps. An empty path has unknown coverage.
	 * @return array{members: list<Record>, coverage: RelationCoverage}
	 */
	public function followPath(Record $owner, array $links): array;
}
