<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

use ON\Data\Record\Record;

/** Set replacement (e.g. 50k -> 2 or replace([])), preserved through Planning. */
final readonly class RelationReplace
{
	/** @var list<Record> */
	public array $targets;

	/** @param list<Record> $targets */
	public function __construct(
		public string $relation,
		array $targets,
		public Origin $origin = Origin::User,
		public ?int $submissionPhase = null,
	) {
		$isolated = [];
		foreach ($targets as $target) {
			$isolated[] = $target;
		}
		$this->targets = $isolated;
	}
}
