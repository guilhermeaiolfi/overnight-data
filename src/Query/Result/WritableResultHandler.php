<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RepresentationSchema;

/**
 * Bridge for writable object export: prepare the query, then track
 * materialized objects into persistence state.
 *
 * Defined in Query so {@see SelectQuery} does not depend on ORM types.
 * Session is the usual implementation callers pass to {@see SelectQuery::writable()}.
 */
interface WritableResultHandler
{
	/**
	 * Prepare a query for writable export before rows are fetched.
	 * The query is the per-fetch execution copy, also supplied to track().
	 *
	 * Compiles fetch schema (and identity maps from that schema). Does not
	 * add INTERNAL identity selections. The returned schema is owned by the
	 * caller for this fetch and passed to {@see track()} (or discarded if the
	 * fetch yields nothing to track).
	 */
	public function prepare(SelectQuery $query): RepresentationSchema;

	/**
	 * Track materialized writable objects after fetch.
	 *
	 * @param list<FetchedRow> $rows Canonical fields and nested rows captured before mapping.
	 * @param list<object> $objects Public objects in the same order as $rows.
	 */
	public function track(
		SelectQuery $query,
		RepresentationSchema $schema,
		array $rows,
		array $objects,
	): void;
}
