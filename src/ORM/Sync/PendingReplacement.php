<?php

declare(strict_types=1);

namespace ON\Data\ORM\Sync;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Mapper\PropertySnapshot;
use ON\Data\ORM\Representation\RepresentationTracker;
use ON\Data\Record\Record;
use function spl_object_id;

/** @internal A replacement as submitted, retained unchanged across flush attempts. */
final readonly class PendingReplacement
{
	private ?ReplacementSnapshot $snapshot;

	/** @param list<Record> $targets */
	public function __construct(
		public Record $owner,
		public RelationInterface $relation,
		public array $targets,
		?RepresentationTracker $tracker = null,
		?PropertySnapshot $reader = null,
		iterable $pending = [],
		?ReplacementSnapshot $snapshot = null,
	) {
		$this->snapshot = $snapshot ?? ($relation->getCardinality()->isMany() && $tracker !== null && $reader !== null
			? new ReplacementSnapshot($tracker, $owner, $relation->getName(), $reader, $pending)
			: null);
	}

	/** @param array<int, Record> $aliases */
	public function rebindRecords(array $aliases): self
	{
		$owner = $aliases[spl_object_id($this->owner)] ?? $this->owner;
		$changed = $owner !== $this->owner;
		$targets = [];
		foreach ($this->targets as $target) {
			$canonical = $aliases[spl_object_id($target)] ?? $target;
			$changed = $changed || $canonical !== $target;
			$targets[] = $canonical;
		}

		return $changed ? new self($owner, $this->relation, $targets, snapshot: $this->snapshot) : $this;
	}

	public function references(Record $record): bool
	{
		return $this->owner === $record || in_array($record, $this->targets, true);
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
