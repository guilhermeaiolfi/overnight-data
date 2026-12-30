<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\RepresentationSchema;
use WeakMap;

interface WritableQuerySessionInterface
{
	/** Reject a foreign or locked session before SQL, including reads that return no rows. */
	public function assertWritable(RepresentationSchema $schema): void;

	/**
	 * Publish one completed fetch. Loader membership is independent of the DTO property coverage.
	 * @param WeakMap<object, RecordRepresentation> $bindings Each mapped occurrence and its baseline.
	 * @param iterable<Record> $records Keyed rows in fetch order, including preloaded rows outside the DTO graph.
	 * @param list<array{slice: RecordSlice, coverage: RelationCoverage, members: list<Record>}> $slices
	 */
	public function track(WeakMap $bindings, iterable $records, array $slices = []): void;
}
