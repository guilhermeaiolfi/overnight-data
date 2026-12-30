<?php

declare(strict_types=1);

namespace ON\Data\ORM\Sync;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Mapper\PropertySnapshot;
use ON\Data\ORM\Representation\RepresentationTracker;
use ON\Data\Record\Record;

/** @internal A replacement as submitted, retained unchanged across flush attempts. */
final readonly class PendingReplacement
{
	private ?ReplacementSnapshot $snapshot;

	/** @param list<Record> $targets */
	public function __construct(
		public Record $owner,
		public RelationInterface $relation,
		public array $targets,
		RepresentationTracker $tracker,
		PropertySnapshot $reader,
		iterable $pending,
	) {
		$this->snapshot = $relation->getCardinality()->isMany()
			? new ReplacementSnapshot($tracker, $owner, $relation->getName(), $reader, $pending)
			: null;
	}

	public function references(Record $record): bool
	{
		return $this->owner->getIdentity() === $record->getIdentity() || $record->isIn($this->targets);
	}

	public function beginEdits(int $phase): ?ReplacementEdits
	{
		return $this->snapshot === null ? null : new ReplacementEdits(
			$this->owner,
			$this->relation,
			$this->targets,
			$this->snapshot,
			$phase,
		);
	}
}
