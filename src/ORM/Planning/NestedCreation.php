<?php

declare(strict_types=1);

namespace ON\Data\ORM\Planning;

use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\RelationLink;

/** @internal Origins and original user values attached to one planned INSERT. */
final readonly class NestedCreation
{
	/**
	 * @param non-empty-list<array{owner: ChangeSet, link: RelationLink, keys: array<string, string>}> $origins
	 * @param array<string, mixed> $values
	 */
	public function __construct(
		public array $origins,
		public array $values,
	) {
	}
}
