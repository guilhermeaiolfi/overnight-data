<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function array_values;
use Closure;
use function count;
use Countable;
use function func_num_args;
use InvalidArgumentException;
use function is_array;
use IteratorAggregate;
use ON\Data\Definition\Collection\CollectionInterface;
use Traversable;

/**
 * Immutable, live read-only view over a collection or exact {@see RecordSlice} in a {@see RecordStore}.
 *
 * Unlike mutable SQL query builders, {@see where()} returns a new query instance
 * and never mutates its receiver. Calling {@see where()} builds or extends a canonical
 * {@see RecordSlice} (strict int|string equality, rejects unknown/duplicate fields), which uses
 * unique or secondary indexes on execution and tracks slice coverage without indexing intermediate
 * {@see where()} steps.
 *
 * Calling {@see filter()} applies an arbitrary PHP callback in memory (slower scan over the
 * collection or current slice bucket) and always reports {@see RelationCoverage::Unknown}.
 *
 * @implements IteratorAggregate<int, Record>
 */
final readonly class RecordQuery implements Countable, IteratorAggregate
{
	/**
	 * @internal
	 * @param list<Closure(Record): bool> $filters
	 */
	public function __construct(
		private RecordStore $store,
		private CollectionInterface $collection,
		private ?RecordSlice $slice = null,
		private array $filters = [],
	) {
	}

	/**
	 * Narrow the query by exact canonical logical field equality (returns a new instance).
	 *
	 * @param string|array<string, mixed> $field
	 */
	public function where(string|array $field, mixed $value = null): self
	{
		if (is_array($field)) {
			if (func_num_args() > 1) {
				throw new InvalidArgumentException('RecordQuery::where() does not accept a value argument when given a field map.');
			}
			$slice = $this->slice === null
				? RecordSlice::fromMap($this->collection, $field)
				: $this->slice->with($field);
		} else {
			if (func_num_args() !== 2) {
				throw new InvalidArgumentException('RecordQuery::where() requires exactly a field name and value.');
			}
			$slice = $this->slice === null
				? new RecordSlice($this->collection, [$field], [$value])
				: $this->slice->with($field, $value);
		}

		return new self($this->store, $this->collection, $slice, $this->filters);
	}

	/**
	 * Narrow results with a PHP predicate evaluated over candidate records.
	 *
	 * Scans the collection (or current slice bucket) in PHP and always yields
	 * {@see RelationCoverage::Unknown} from {@see getCoverage()}.
	 *
	 * @param Closure(Record): bool $predicate
	 */
	public function filter(Closure $predicate): self
	{
		return new self($this->store, $this->collection, $this->slice, [...$this->filters, $predicate]);
	}

	/** @return list<Record> Matching records in stable collection insertion order. */
	public function getAll(): array
	{
		$bucket = $this->store->readRecords($this->collection, $this->slice, ordered: true);
		if ($this->filters === []) {
			return array_values($bucket);
		}

		$matches = [];
		foreach ($bucket as $record) {
			if ($this->matchesFilters($record)) {
				$matches[] = $record;
			}
		}

		return $matches;
	}

	/** Return the first matching record in stable collection insertion order, or null. */
	public function getOne(): ?Record
	{
		$bucket = $this->store->readRecords($this->collection, $this->slice, ordered: true);
		foreach ($bucket as $record) {
			if ($this->matchesFilters($record)) {
				return $record;
			}
		}

		return null;
	}

	public function count(): int
	{
		$bucket = $this->store->readRecords($this->collection, $this->slice, ordered: false);
		if ($this->filters === []) {
			return count($bucket);
		}

		$count = 0;
		foreach ($bucket as $record) {
			if ($this->matchesFilters($record)) {
				$count++;
			}
		}

		return $count;
	}

	public function isEmpty(): bool
	{
		$bucket = $this->store->readRecords($this->collection, $this->slice, ordered: false);
		if ($this->filters === []) {
			return $bucket === [];
		}

		foreach ($bucket as $record) {
			if ($this->matchesFilters($record)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Return recorded slice coverage for exact where() equality criteria.
	 * Always returns {@see RelationCoverage::Unknown} when unsliced or after filter().
	 */
	public function getCoverage(): RelationCoverage
	{
		if ($this->slice === null || $this->filters !== []) {
			return RelationCoverage::Unknown;
		}

		return $this->store->readCoverage($this->slice);
	}

	/** @return Traversable<int, Record> */
	public function getIterator(): Traversable
	{
		$bucket = $this->store->readRecords($this->collection, $this->slice, ordered: true);
		foreach ($bucket as $record) {
			if ($this->matchesFilters($record)) {
				yield $record;
			}
		}
	}

	private function matchesFilters(Record $record): bool
	{
		foreach ($this->filters as $predicate) {
			if (! $predicate($record)) {
				return false;
			}
		}

		return true;
	}
}
