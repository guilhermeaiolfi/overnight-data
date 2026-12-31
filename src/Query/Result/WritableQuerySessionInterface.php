<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use ON\Data\Schema\RepresentationSchema;
use WeakMap;

interface WritableQuerySessionInterface
{
	/** Reject a foreign or locked session before SQL, including reads that return no rows. */
	public function assertWritable(RepresentationSchema $schema): void;

	/** @param WeakMap<object, RecordRepresentation> $bindings Each mapped occurrence and its query representation. */
	public function track(WeakMap $bindings): void;
}
