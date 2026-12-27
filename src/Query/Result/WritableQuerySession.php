<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationSchema;
use WeakMap;

/**
 * The part of a session that SelectQuery needs to load and register writable objects.
 *
 * @phpstan-type ObservedSlice array{
 *     fields: list<string>,
 *     values: list<mixed>,
 *     coverage: RelationLoadKnowledge,
 * }
 * @phpstan-type CollectionObservation array{
 *     collection: CollectionInterface,
 *     rows: list<array<string, mixed>>,
 *     slices: list<ObservedSlice>,
 * }
 */
interface WritableQuerySession
{
	/** Return the destination for direct reads, or null to export logical rows. */
	public function records(): ?RecordStore;

	/**
	 * Prepare a query for writable export before rows are fetched.
	 * The query is the per-fetch execution copy. The same schema is passed to
	 * {@see attach()} or {@see track()} after mapping succeeds.
	 */
	public function prepare(SelectQuery $query): RepresentationSchema;

	/**
	 * Track materialized writable objects after fetch (external / logical-row producers).
	 *
	 * @param list<FetchedRow> $rows Canonical fields, mapped instances and coverage for every nested relation.
	 * @param list<CollectionObservation> $observations Logical correlation fields and branch-local coverage.
	 */
	public function track(
		SelectQuery $query,
		RepresentationSchema $schema,
		array $rows,
		array $observations,
	): void;

	/**
	 * Attach mapped objects directly from contextual selections already bound on
	 * canonical records in {@see records()} during a managed session read.
	 *
	 * @param list<object> $objects
	 * @param WeakMap<object, array{Record, object}> $bindings Mapped object => [starting Record, execution context].
	 */
	public function attach(
		RepresentationSchema $schema,
		array $objects,
		WeakMap $bindings,
	): void;
}
