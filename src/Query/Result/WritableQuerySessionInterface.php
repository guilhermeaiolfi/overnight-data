<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use ON\Data\Schema\RepresentationSchema;

interface WritableQuerySessionInterface
{
	/** Reject a foreign or locked session before SQL, including reads that return no rows. */
	public function assertWritable(RepresentationSchema $schema): void;

	/** @param list<object> $objects Mapped roots in result order. */
	public function track(array $objects, RepresentationBuilder $builder): void;
}
