<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\RepresentationSchema;
use WeakMap;

/**
 * The part of a session that SelectQuery needs to load and register writable objects.
 */
interface WritableQuerySessionInterface
{
	public function getRecordStore(): RecordStore;

	/**
	 * Prepare a query for writable export before rows are fetched.
	 * The query is the per-fetch execution copy. The same schema is passed to
	 * {@see attach()} after mapping succeeds.
	 */
	public function prepare(SelectQuery $query): RepresentationSchema;

	/**
	 * Attach mapped objects directly from contextual selections already bound on
	 * canonical records in {@see getRecordStore()} during a managed session read.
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
