<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationSchema;

/**
 * Extended writable result handler that receives logical row and slice
 * observations captured by {@see LoadRuntime} and relation loaders during a
 * successful fetch. Row keys are logical field names and values use the
 * query executor's mapped representation.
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
interface ObservedWritableResultHandler extends WritableResultHandler
{
	/**
	 * Track materialized writable objects along with logical relation
	 * observations captured during fetch. Called in place of {@see track()}
	 * once the full fetch succeeds.
	 *
	 * @param list<array<string, mixed>> $rawRows
	 * @param list<object> $objects
	 * @param list<CollectionObservation> $observations
	 */
	public function trackObserved(
		SelectQuery $query,
		RepresentationSchema $schema,
		array $rawRows,
		array $objects,
		array $observations,
	): void;
}
