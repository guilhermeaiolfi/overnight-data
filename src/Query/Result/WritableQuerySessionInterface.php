<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use Closure;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\RepresentationSchema;
use WeakMap;

/**
 * The part of a session that SelectQuery needs to load and register writable objects.
 */
interface WritableQuerySessionInterface
{
	/**
	 * @template T
	 * @param Closure(RecordStore): T $operation
	 * @return T
	 */
	public function read(Closure $operation): mixed;

	/**
	 * Prepare a query for writable export before rows are fetched.
	 * The query is the per-fetch execution copy. The same schema is passed to
	 * {@see attach()} after mapping succeeds.
	 */
	public function prepare(SelectQuery $query): RepresentationSchema;

	/**
	 * Attach mapped objects using query-time {@see RecordRepresentation} instances
	 * produced during a managed session read.
	 *
	 * @param list<object> $objects
	 * @param WeakMap<object, RecordRepresentation> $bindings Mapped object => query-time RecordRepresentation.
	 */
	public function attach(
		RepresentationSchema $schema,
		array $objects,
		WeakMap $bindings,
	): void;
}
