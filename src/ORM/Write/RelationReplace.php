<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

use ON\Data\Record\Record;

/** Set replacement (e.g. 50k -> 2 or replace([])), preserved through Planning. */
final readonly class RelationReplace
{
	/** @param list<Record> $targets */
	public function __construct(
		public string $relation,
		public array $targets,
		public Origin $origin = Origin::User,
		public ?int $submissionPhase = null,
	) {
	}
}
