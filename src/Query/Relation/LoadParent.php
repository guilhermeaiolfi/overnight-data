<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Record\Record;

/**
 * Read-only view of a parent load level exposed to {@see Load::getParent()}.
 *
 * Keeps runtime branch orchestration, storage, and lifecycle plumbing off the
 * loader-author surface.
 */
final readonly class LoadParent
{
	/** @internal */
	public function __construct(private LoadBranch $branch)
	{
	}

	public function getCollection(): CollectionInterface
	{
		return $this->branch->getCollection();
	}

	public function getLabel(): string
	{
		return $this->branch->getLabel();
	}

	/** @return list<Record> */
	public function getRecords(): array
	{
		return $this->branch->getRecords();
	}

	/**
	 * Distinct non-null key tuples across all records currently loaded on the parent.
	 *
	 * @param list<string> $fields
	 * @return list<array<string, scalar>>
	 */
	public function getDistinctKeyValues(array $fields): array
	{
		return $this->branch->getDistinctKeyValues($fields);
	}

	/**
	 * @param list<string> $fields
	 * @return list<scalar>|null
	 */
	public function extractTuple(Record $record, array $fields): ?array
	{
		return $this->branch->extractTuple($record, $fields);
	}

	/**
	 * Record own-level fields required on the parent for identity or join correlation.
	 *
	 * @param list<string> $fieldNames
	 * @return list<string>
	 */
	public function requireFields(array $fieldNames): array
	{
		return $this->branch->requireFields($fieldNames);
	}

	/**
	 * Logical fields and their SQL aliases on the parent, excluding projection-only values.
	 *
	 * @return array<string, string>
	 */
	public function getColumns(): array
	{
		return $this->branch->getColumns();
	}

	public function hasSource(): bool
	{
		return $this->branch->getFetchMapping()->isMapped($this->branch);
	}

	public function has(string $key): bool
	{
		return $this->branch->has($key);
	}

	public function get(string $key): mixed
	{
		return $this->branch->get($key);
	}

	public function getParent(): ?self
	{
		return $this->branch->getParent()?->asParent();
	}
}
