<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationSchema;

/**
 * Bridge for writable object export: prepare the query, then track
 * materialized objects into persistence state.
 *
 * Defined in Query so {@see SelectQuery} does not depend on ORM types.
 * Session is the usual implementation callers pass to {@see SelectQuery::writable()}.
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
interface WritableResultHandler
{
	/**
	 * Prepare a query for writable export before rows are fetched.
	 * The query is the per-fetch execution copy, also supplied to track().
	 *
	 * Return the schema used to capture logical source fields and identities.
	 * The caller supplies the same schema to {@see track()} after mapping succeeds.
	 */
	public function prepare(SelectQuery $query): RepresentationSchema;

	/**
	 * Track materialized writable objects after fetch.
	 *
	 * @param list<FetchedRow> $rows Canonical fields and nested rows captured before mapping.
	 * @param list<object> $objects Public objects in the same order as $rows.
	 * @param list<CollectionObservation> $observations Logical correlation fields and branch-local coverage.
	 */
	public function track(
		SelectQuery $query,
		RepresentationSchema $schema,
		array $rows,
		array $objects,
		array $observations,
	): void;
}
