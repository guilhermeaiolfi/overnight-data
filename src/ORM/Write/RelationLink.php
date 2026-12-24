<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

use InvalidArgumentException;
use ON\Data\ORM\Record\Record;

/** Vínculo individual (Link/Unlink) dentro de um ChangeSet. */
final readonly class RelationLink
{
	public function __construct(
		public string $relation,
		public string $action, // 'link' | 'unlink'
		public Record $target,
		public Origin $origin = Origin::User,
	) {
		if ($action !== 'link' && $action !== 'unlink') {
			throw new InvalidArgumentException("RelationLink action must be 'link' or 'unlink'.");
		}
	}
}
