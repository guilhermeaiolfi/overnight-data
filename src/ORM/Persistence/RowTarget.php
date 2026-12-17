<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\RuntimeDefinition;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Record\RecordSnapshot;

final readonly class RowTarget
{
	/**
	 * @param array<string, mixed> $fields
	 * @param list<array{field: string, value: mixed}> $valueAgreements
	 */
	private function __construct(
		private CollectionInterface $collection,
		private ?RecordSnapshot $record,
		private array $fields,
		private array $valueAgreements = [],
	) {
	}

	public static function record(RecordSnapshot $record): self
	{
		return new self($record->getCollection(), $record, []);
	}

	public static function collection(CollectionInterface $collection): self
	{
		RuntimeDefinition::assertBuilt($collection, 'RowTarget::collection()');

		return new self($collection, null, []);
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param array<string, mixed> ...$moreFields
	 */
	public static function unique(CollectionInterface $collection, array $fields, array ...$moreFields): self
	{
		RuntimeDefinition::assertBuilt($collection, 'RowTarget::unique()');
		$merged = [];
		$agreements = [];

		foreach ([$fields, ...$moreFields] as $group) {
			foreach ($group as $field => $value) {
				if (! is_string($field) || $field === '') {
					throw new InvalidCommandException('Unique row target field names must be non-empty strings.');
				}

				if ($value === null) {
					throw new InvalidCommandException(sprintf(
						"Unique row target field '%s' for collection '%s' cannot be null.",
						$field,
						$collection->getName(),
					));
				}

				if (array_key_exists($field, $merged)) {
					$agreements[] = ['field' => $field, 'value' => $value];
				} else {
					$merged[$field] = $value;
				}
			}
		}

		if ($merged === []) {
			throw new InvalidCommandException('Unique row target fields cannot be empty.');
		}

		return new self($collection, null, $merged, $agreements);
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
		return $this->record === null && $this->fields !== [];
	}

	public function isAnonymous(): bool
	{
		return $this->record === null && $this->fields === [];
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

	/**
	 * @return list<array{field: string, value: mixed}>
	 */
	public function getValueAgreements(): array
	{
		return $this->valueAgreements;
	}
}
