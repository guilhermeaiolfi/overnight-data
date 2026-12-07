<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Record\RecordSnapshot;

final readonly class RowTarget
{
	/**
	 * @param array<string, mixed> $fields
	 */
	private function __construct(
		private CollectionInterface $collection,
		private ?RecordSnapshot $record,
		private array $fields,
	) {
	}

	public static function record(RecordSnapshot $record): self
	{
		return new self($record->getCollection(), $record, []);
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	public static function unique(CollectionInterface $collection, array $fields): self
	{
		if ($fields === []) {
			throw new InvalidCommandException('Unique row target fields cannot be empty.');
		}

		foreach ($fields as $field => $_) {
			if (! is_string($field) || $field === '') {
				throw new InvalidCommandException('Unique row target field names must be non-empty strings.');
			}
		}

		return new self($collection, null, $fields);
	}

	public function getCollection(): CollectionInterface
	{
		return $this->collection;
	}

	public function isRecord(): bool
	{
		return $this->record !== null;
	}

	public function isUnique(): bool
	{
		return $this->record === null;
	}

	public function getRecord(): ?RecordSnapshot
	{
		return $this->record;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getFields(): array
	{
		return $this->fields;
	}
}
