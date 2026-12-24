<?php

declare(strict_types=1);

namespace ON\Data\ORM\Planning;

use function array_key_exists;
use ON\Data\ORM\Record\Record;
use function ON\Data\ORM\Support\collectionFieldColumn;
use function ON\Data\ORM\Support\collectionPrimaryKey;
use RuntimeException;

/** Referência simbólica a um valor ainda não materializado (ex.: PK gerada na Execution). */
final readonly class ValueRef
{
	private function __construct(
		public string $kind,
		public Record $record,
		public ?string $field = null,
	) {
	}

	public static function keyOf(Record $record): self
	{
		return new self('key_of', $record);
	}

	public static function fieldOf(Record $record, string $field): self
	{
		return new self('field_of', $record, $field);
	}

	public function fieldName(): string
	{
		if ($this->field !== null) {
			return $this->field;
		}
		$pk = collectionPrimaryKey($this->record->collection);
		if ($pk === []) {
			throw new RuntimeException("Collection '{$this->record->collection->getName()}' has no primary key for ValueRef::keyOf().");
		}

		return $pk[0];
	}

	/**
	 * @internal Lê a linha provisória antes do Record, preservando a diferença entre nulo e ausente.
	 * @param array<string, mixed> $provisional
	 */
	public function read(array $provisional, bool &$found): mixed
	{
		$column = collectionFieldColumn($this->record->collection, $this->fieldName());
		if (array_key_exists($column, $provisional)) {
			$found = true;

			return $provisional[$column];
		}
		$found = $this->record->has($column);

		return $found ? $this->record->get($column) : null;
	}

	public function equals(self $other): bool
	{
		return $this->record === $other->record && $this->fieldName() === $other->fieldName();
	}
}
