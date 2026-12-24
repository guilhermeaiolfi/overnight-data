<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

use ON\Data\ORM\Record\Record;

/** Substituição de conjunto (ex.: 50k -> 2 ou replace([])), preservada até o Planning. */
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
