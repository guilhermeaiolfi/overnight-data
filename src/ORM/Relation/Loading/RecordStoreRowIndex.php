<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Loading;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;

/**
 * Thin ORM adapter bridging RecordStore to Query's RowIndexInterface<Record>.
 *
 * @implements RowIndexInterface<Record>
 */
final readonly class RecordStoreRowIndex implements RowIndexInterface
{
	public function __construct(private RecordStore $memory)
	{
	}

	public function read(mixed $row, array $columns): ?array
	{
		$out = [];
		foreach ($columns as $col) {
			$field = $row->collection->getFieldNameByColumn($col);
			if (! $row->has($field)) {
				return null;
			}
			$out[$col] = $row->get($field);
		}

		return $out;
	}

	public function findUnique(CollectionInterface $collection, array $columns, array $values): mixed
	{
		return $this->memory->findUnique($collection, array_map($collection->getFieldNameByColumn(...), $columns), $values);
	}

	public function findBy(CollectionInterface $collection, array $columns, array $values): array
	{
		return $this->memory->findBy($collection, array_map($collection->getFieldNameByColumn(...), $columns), $values);
	}

	public function coverage(CollectionInterface $collection, array $columns, array $values): RelationCoverage
	{
		return $this->memory->coverage($collection, array_map($collection->getFieldNameByColumn(...), $columns), $values);
	}
}
