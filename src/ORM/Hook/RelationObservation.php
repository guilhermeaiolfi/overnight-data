<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use ArrayObject;
use InvalidArgumentException;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Key;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationMutationInterface;
use ON\Data\ORM\Write\RelationUnlink;
use ON\Data\Record\Record;
use ON\Data\Record\RecordIndexInterface;
use ON\Data\Record\RecordStore;

/** Report related links without submitting another write. Valid for one planned mutation and command. */
final class RelationObservation extends FlushScope
{
	/**
	 * @internal
	 * @param ArrayObject<int, RelationLink|RelationUnlink> $links
	 */
	public function __construct(
		Attempt $attempt,
		private readonly RelationInterface $relation,
		private readonly ?Record $record,
		private readonly ArrayObject $links,
	) {
		parent::__construct($attempt);
	}

	public function getRelation(): RelationInterface
	{
		$this->active();

		return $this->relation;
	}

	/** The command target, or null for a collective write. */
	public function getRecord(): ?Record
	{
		$this->active();

		return $this->record;
	}

	public function getRecords(): RecordIndexInterface
	{
		return $this->active()->getStore() ?? new RecordStore();
	}

	/** Get a reference shared within this attempt without loading or publishing a row. */
	public function reference(Key $key): Record
	{
		$attempt = $this->active();

		return $attempt->getStore()?->find($key) ?? $attempt->reference($key);
	}

	public function observe(RelationMutationInterface $link): void
	{
		$this->active();
		if (! $link instanceof RelationLink && ! $link instanceof RelationUnlink) {
			throw new InvalidArgumentException('Only individual links and unlinks can be observed.');
		}

		$path = $link->owner->collection->getRelation($link->relation)?->getRelationPath()
			?? throw new InvalidArgumentException("Unknown observed relation '{$link->relation}'.");
		$occurrence = $link instanceof RelationUnlink ? $link->occurrence : null;
		if ($occurrence !== null) {
			$steps = array_filter($path->resultLinks(), static fn ($step) => $step->getParent() === $occurrence->collection);
			if ($steps === []) {
				throw new InvalidArgumentException("Invalid occurrence for '{$link->relation}'.");
			}
		}
		$destination = $path->destination;
		if ($destination === null) {
			$last = array_key_last($path->steps);
			$source = $last === 0 ? $link->owner : $occurrence;
			if ($source === null || $source->collection !== $path->steps[$last]->getParent()) {
				throw new InvalidArgumentException("Missing source for dynamic relation '{$link->relation}'.");
			}
			$destination = $path->resolveStep($last, $this->getCurrent($source)->getFields())->target;
		}
		if ($destination !== $link->target->collection) {
			throw new InvalidArgumentException("Observation target does not belong to relation '{$link->relation}'.");
		}
		$this->links[] = $link;
	}
}
