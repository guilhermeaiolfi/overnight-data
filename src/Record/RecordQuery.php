<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function array_keys;
use ArrayIterator;
use Closure;
use function count;
use Countable;
use function func_num_args;
use InvalidArgumentException;
use function is_array;
use IteratorAggregate;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Support\ValueComparison;
use Traversable;

/**
 * Composable read-only query over records of a collection in a {@see RecordStore}.
 *
 * Equality criteria on declared unique keys use O(1) unique-index lookups without
 * materializing secondary indexes. Other int|string criteria use secondary indexes
 * built lazily on first lookup.
 *
 * @implements IteratorAggregate<int, Record>
 */
final readonly class RecordQuery implements Countable, IteratorAggregate
{
	/**
	 * @param array<string, mixed> $criteria
	 * @param list<Closure(Record): bool> $filters
	 */
	public function __construct(
		private CollectionInterface $collection,
		private RecordQuerySource $source,
		private array $criteria = [],
		private array $filters = [],
	) {
	}

	/**
	 * Narrow results by exact field equality (logical field names and canonical PHP values).
	 *
	 * @param string|array<string, mixed> $field
	 */
	public function where(string|array $field, mixed $value = null): self
	{
		if (is_array($field)) {
			if (func_num_args() > 1) {
				throw new InvalidArgumentException('RecordQuery::where() does not accept a value argument when given a field map.');
			}
			$criteria = $this->criteria;
			foreach ($field as $name => $expected) {
				$criteria[$name] = $expected;
			}

			return new self($this->collection, $this->source, $criteria, $this->filters);
		}

		$criteria = $this->criteria;
		$criteria[$field] = $value;

		return new self($this->collection, $this->source, $criteria, $this->filters);
	}

	/**
	 * Narrow results using a predicate over candidate records.
	 *
	 * @param Closure(Record): bool $predicate
	 */
	public function filter(Closure $predicate): self
	{
		return new self($this->collection, $this->source, $this->criteria, [...$this->filters, $predicate]);
	}

	/**
	 * Match a single record by any declared unique key present in $fields,
	 * also honoring any criteria/filters already applied to this query.
	 *
	 * @param array<string, mixed> $fields
	 */
	public function matchUnique(array $fields): ?Record
	{
		$record = ($this->source->matchUnique)($this->collection, $fields);
		if ($record === null) {
			return null;
		}

		return $this->matchesRemaining($record, $this->criteria, $this->filters) ? $record : null;
	}

	/** @return list<Record> Matches in collection insertion order. */
	public function getAll(): array
	{
		[$candidates, $remaining] = ($this->source->resolve)($this->collection, $this->criteria);
		if ($remaining === [] && $this->filters === []) {
			return $candidates;
		}

		$matches = [];
		foreach ($candidates as $record) {
			if ($this->matchesRemaining($record, $remaining, $this->filters)) {
				$matches[] = $record;
			}
		}

		return $matches;
	}

	public function first(): ?Record
	{
		[$candidates, $remaining] = ($this->source->resolve)($this->collection, $this->criteria);
		foreach ($candidates as $record) {
			if ($this->matchesRemaining($record, $remaining, $this->filters)) {
				return $record;
			}
		}

		return null;
	}

	public function count(): int
	{
		if ($this->criteria === [] && $this->filters === []) {
			return ($this->source->count)($this->collection);
		}

		return count($this->getAll());
	}

	public function isEmpty(): bool
	{
		return $this->first() === null;
	}

	/**
	 * Return recorded slice coverage for the exact equality criteria of this query.
	 */
	public function getCoverage(): RelationCoverage
	{
		if ($this->filters !== []) {
			throw new LogicException('RecordQuery::getCoverage() cannot be called after filter().');
		}
		if ($this->criteria === []) {
			throw new LogicException('RecordQuery::getCoverage() requires at least one where() equality criterion.');
		}

		$fields = array_keys($this->criteria);
		$values = KeyTuple::extract($fields, $this->criteria);
		if ($values === null) {
			return RelationCoverage::Unknown;
		}

		return ($this->source->coverage)($this->collection, $fields, $values);
	}

	/** @return Traversable<int, Record> */
	public function getIterator(): Traversable
	{
		return new ArrayIterator($this->getAll());
	}

	/**
	 * @param array<string, mixed> $remaining
	 * @param list<Closure(Record): bool> $filters
	 */
	private function matchesRemaining(Record $record, array $remaining, array $filters): bool
	{
		foreach ($remaining as $field => $expected) {
			if (! $record->has($field) || ! ValueComparison::equals($record->get($field), $expected)) {
				return false;
			}
		}
		foreach ($filters as $filter) {
			if (! $filter($record)) {
				return false;
			}
		}

		return true;
	}
}
