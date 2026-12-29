<?php

declare(strict_types=1);

namespace ON\Data\Record;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Key;

/** Read-only navigation over confirmed logical fields. */
interface RecordIndexInterface
{
	public function find(Key|RecordSlice $key): ?Record;

	/** @param array<string, mixed> $fields */
	public function matchIdentity(CollectionInterface $collection, array $fields): ?Record;

	public function getRecords(CollectionInterface|RecordSlice $scope): RecordSet;

	public function getCoverage(RecordSlice $slice): RelationCoverage;

	/** @return array{members: list<Record>, coverage: RelationCoverage} */
	public function follow(Record $source, RelationSchema $link): array;

	/**
	 * @param list<RelationSchema> $links Ordered structural steps. An empty path has unknown coverage.
	 * @return array{members: list<Record>, coverage: RelationCoverage}
	 */
	public function followPath(Record $owner, array $links): array;
}
