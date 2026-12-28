<?php

declare(strict_types=1);

namespace ON\Data\ORM\Planning;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Record\Record;

/** @internal Read-only view over staged write effects held until an attempt commits. */
interface StagedRecordStateInterface
{
	/** @return array<string, mixed>|null Merged working fields, or null when untouched, removed, or evicted. */
	public function stagedFields(Record $record): ?array;

	public function readObservedField(Record $record, string $field, bool &$found): mixed;

	public function isRemoved(Record $record): bool;

	public function isEvicted(Record $record): bool;

	public function isCreated(Record $record): bool;

	/** @return list<Record> */
	public function stagedAliveRecords(CollectionInterface $collection): array;

	/**
	 * @param list<string> $fields
	 * @param list<int|string> $values
	 */
	public function isSliceInvalidated(CollectionInterface $collection, array $fields, array $values): bool;

	public function isCollectionInvalidated(CollectionInterface $collection): bool;
}
