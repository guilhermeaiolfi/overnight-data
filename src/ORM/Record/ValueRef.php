<?php

declare(strict_types=1);

namespace ON\Data\ORM\Record;

use DateTimeInterface;
use ON\Data\ORM\Exception\StateException;

final class ValueRef
{
	/** @param non-empty-list<array{record: RecordState, field: string}> $sources */
	private function __construct(private readonly array $sources)
	{
	}

	public static function field(RecordState $record, string $field): self
	{
		if ($field === '') {
			throw new StateException('Value reference field name cannot be empty.');
		}

		return new self([['record' => $record, 'field' => $field]]);
	}

	public function matching(self $other): self
	{
		return $this->equals($other) ? $this : new self([...$this->sources, ...$other->sources]);
	}

	/** @return non-empty-list<array{record: RecordState, field: string}> */
	public function getSources(): array
	{
		return $this->sources;
	}

	public function getRecord(): RecordState
	{
		return $this->sources[0]['record'];
	}

	public function getField(): string
	{
		return $this->sources[0]['field'];
	}

	public function isResolved(): bool
	{
		return $this->getUnresolvedSources() === [];
	}

	/** @return list<array{record: RecordState, field: string}> */
	public function getUnresolvedSources(): array
	{
		$unresolved = [];
		foreach ($this->sources as ['record' => $record, 'field' => $field]) {
			$value = $record->hasValue($field) ? $record->getValue($field) : null;
			if ($value === null || $value instanceof self) {
				$unresolved[] = ['record' => $record, 'field' => $field];
			}
		}

		return $unresolved;
	}

	public function resolve(): mixed
	{
		$unresolved = $this->getUnresolvedSources();
		if ($unresolved !== []) {
			['record' => $record, 'field' => $field] = $unresolved[0];

			throw new StateException(sprintf(
				"Value reference '%s.%s' on record '%s' is unresolved.",
				$record->getCollection()->getName(),
				$field,
				$record->getStateHash(),
			));
		}

		$value = $this->getRecord()->getValue($this->getField());
		foreach (array_slice($this->sources, 1) as ['record' => $record, 'field' => $field]) {
			if (! self::valuesMatch($value, $record->getValue($field))) {
				throw new StateException(sprintf(
					"Value references '%s.%s' and '%s.%s' must match.",
					$this->getRecord()->getCollection()->getName(),
					$this->getField(),
					$record->getCollection()->getName(),
					$field,
				));
			}
		}

		return $value;
	}

	/** @internal Compares the canonical PHP values of two sources for one field. */
	public static function valuesMatch(mixed $left, mixed $right): bool
	{
		return $left === $right || (
			$left instanceof DateTimeInterface && $right instanceof DateTimeInterface
			&& $left->format('Y-m-d H:i:s.uP') === $right->format('Y-m-d H:i:s.uP')
		);
	}

	public function equals(self $other): bool
	{
		return $this->sources === $other->sources;
	}
}
