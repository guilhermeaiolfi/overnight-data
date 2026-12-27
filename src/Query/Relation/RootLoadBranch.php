<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Record\RecordRead;

final class RootLoadBranch extends LoadBranch
{
	public function __construct(
		private readonly SelectQuery $query,
		?RecordRead $read = null,
	) {
		parent::__construct(read: $read);
	}

	/** @internal Register a correlation-only owner without confirming it. */
	public function seed(array $fields): Record
	{
		return $this->register($this->seed = new Record($this->getCollection(), initialFields: $fields));
	}

	private ?Record $seed = null;

	public function fields(Record $record): array
	{
		return $record === $this->seed ? $record->fields() : parent::fields($record);
	}

	public function readField(Record $record, string $field, mixed &$value): bool
	{
		if ($record === $this->seed) {
			if (! $record->has($field)) {
				return false;
			}
			$value = $record->get($field);

			return true;
		}

		return parent::readField($record, $field, $value);
	}

	public function getCollection(): CollectionInterface
	{
		return $this->query->getCollection();
	}

	public function getProjectionLevel(): SelectQuery
	{
		return $this->query;
	}
}
