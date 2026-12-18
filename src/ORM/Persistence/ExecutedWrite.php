<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\RuntimeDefinition;
use ON\Data\Key;
use ON\Data\ORM\Record\RecordSnapshot;

final readonly class ExecutedWrite
{
	/**
	 * @param array<string, mixed> $identity
	 * @param array<string, mixed> $uniqueIdentity
	 * @param array<string, mixed> $values
	 * @param array<string, mixed> $generatedValues
	 */
	public function __construct(
		public RowEffectOperation $operation,
		public CollectionInterface $collection,
		public ?RecordSnapshot $record,
		public array $identity,
		public array $uniqueIdentity,
		public array $values,
		public array $generatedValues,
		public CommandInterface $command,
		public CommandResult $result,
		public bool $removesRecord,
		public ?string $relationOwnerHash = null,
	) {
		RuntimeDefinition::assertBuilt($collection, 'ExecutedWrite');
	}

	public function getKey(): ?Key
	{
		if (! $this->collection->hasPrimaryKey()) {
			return null;
		}

		$keyValues = [];
		foreach ($this->collection->getPrimaryKey() as $field) {
			if (! array_key_exists($field, $this->identity) || $this->identity[$field] === null) {
				return null;
			}

			$keyValues[$field] = $this->identity[$field];
		}

		return $this->collection->getKey($keyValues);
	}

	public function getAffectedRows(): int
	{
		return $this->result->getAffectedRows();
	}

	public function wasApplied(): bool
	{
		return $this->result->getAffectedRows() > 0;
	}
}
