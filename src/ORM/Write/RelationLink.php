<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

use InvalidArgumentException;
use ON\Data\Record\KeyTuple;
use ON\Data\Record\Record;

/** Individual relation mutation (Link/Unlink) within a ChangeSet. */
final readonly class RelationLink
{
	public function __construct(
		public string $relation,
		public string $action, // 'link' | 'unlink'
		public Record $target,
		public Origin $origin = Origin::User,
		public ?Record $occurrence = null,
	) {
		if ($action !== 'link' && $action !== 'unlink') {
			throw new InvalidArgumentException("RelationLink action must be 'link' or 'unlink'.");
		}
	}

	/** Identity of this change within its owner, independent of who reported it. */
	public function getIdentity(): string
	{
		return KeyTuple::encode([$this->relation, $this->action, $this->target->getIdentity(), $this->occurrence?->getIdentity() ?? '']);
	}
}
