<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function array_values;
use Closure;
use function count;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * Resolved read-only membership snapshot of canonical {@see Record} references.
 *
 * @implements IteratorAggregate<int, Record>
 */
final readonly class RecordSet implements Countable, IteratorAggregate
{
	/**
	 * @internal
	 * @param array<int, Record> $records
	 */
	public function __construct(private array $records = [])
	{
	}

	/**
	 * Return a new set containing only records matching the predicate, preserving order.
	 *
	 * @param Closure(Record): bool $predicate
	 */
	public function filter(Closure $predicate): self
	{
		$matches = [];
		foreach ($this->records as $record) {
			if ($predicate($record)) {
				$matches[] = $record;
			}
		}

		return new self($matches);
	}

	/** @return list<Record> */
	public function getAll(): array
	{
		return array_values($this->records);
	}

	public function getFirst(): ?Record
	{
		foreach ($this->records as $record) {
			return $record;
		}

		return null;
	}

	public function isEmpty(): bool
	{
		return $this->records === [];
	}

	public function count(): int
	{
		return count($this->records);
	}

	/** @return Traversable<int, Record> */
	public function getIterator(): Traversable
	{
		foreach ($this->records as $record) {
			yield $record;
		}
	}
}
