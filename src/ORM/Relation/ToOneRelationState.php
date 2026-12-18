<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use Closure;
use ON\Data\ORM\CheckpointableInterface;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\Schema\RelationLoadKnowledge;

final class ToOneRelationState implements RelationStateInterface, CheckpointableInterface
{
	use MemberWrites;

	private ?RecordState $baselineTarget;
	private ?RecordState $target;
	private RelationLoadKnowledge $loadKnowledge;
	private bool $assigned = false;
	private bool $nestedCreate = false;

	public function __construct(
		private readonly RecordState $owner,
		private readonly string $relationName,
		?RecordState $target = null,
		?bool $baselineKnown = null,
	) {
		if (trim($relationName) === '') {
			throw new StateException('To-one relation name cannot be empty.');
		}

		$this->baselineTarget = $target;
		$this->target = $target;
		$known = $baselineKnown ?? ($target !== null || $owner->isNew());
		$this->loadKnowledge = $known ? RelationLoadKnowledge::Full : RelationLoadKnowledge::Unknown;
	}

	public static function known(
		RecordState $owner,
		string $relationName,
		?RecordState $target = null,
	): self {
		return new self($owner, $relationName, $target, true);
	}

	public function getOwner(): RecordState
	{
		return $this->owner;
	}

	public function getRelationName(): string
	{
		return $this->relationName;
	}

	public function getTarget(): ?RecordState
	{
		return $this->target;
	}

	public function getBaselineTarget(): ?RecordState
	{
		return $this->baselineTarget;
	}

	public function getLoadKnowledge(): RelationLoadKnowledge
	{
		return $this->loadKnowledge;
	}

	public function isUnloaded(): bool
	{
		return $this->loadKnowledge === RelationLoadKnowledge::Unknown;
	}

	public function isBaselineKnown(): bool
	{
		return $this->loadKnowledge === RelationLoadKnowledge::Full;
	}

	public function isNestedCreate(): bool
	{
		return $this->nestedCreate;
	}

	public function set(?RecordState $target, bool $nestedCreate = false): void
	{
		if ($nestedCreate && $this->assigned && $this->target !== null && $this->target !== $target) {
			throw new StateException("Relation '$this->relationName' already has a pending target.");
		}
		$this->nestedCreate = $nestedCreate;
		if (($this->isBaselineKnown() || $this->assigned) && $this->target?->getStateHash() === $target?->getStateHash()) {
			return;
		}

		$this->clearMemberWrites();
		$this->target = $target;
		$this->assigned = true;
	}

	public function mergeBaseline(?RecordState $target, bool $known): void
	{
		$hasPendingEdit = $this->hasChanges();
		if (! $known || ($this->isBaselineKnown() && $hasPendingEdit)) {
			return;
		}

		$this->baselineTarget = $target;
		$this->loadKnowledge = RelationLoadKnowledge::Full;
		if (! $hasPendingEdit) {
			$this->target = $target;
			$this->nestedCreate = false;
			$this->assigned = false;
		}
	}

	public function clear(): void
	{
		$this->set(null);
	}

	public function hasTarget(): bool
	{
		return $this->target !== null;
	}

	public function hasChanges(): bool
	{
		return $this->isBaselineKnown()
			? $this->baselineTarget?->getStateHash() !== $this->target?->getStateHash()
			: $this->assigned;
	}

	public function clearChanges(): void
	{
		$this->baselineTarget = $this->target;
		if ($this->assigned) {
			$this->loadKnowledge = RelationLoadKnowledge::Full;
		}
		$this->nestedCreate = false;
		$this->assigned = false;
	}

	/**
	 * Clear baseline or current targets whose records were deleted or evicted.
	 *
	 * @param array<string, true> $stateHashes
	 * @internal
	 */
	public function purgeRecords(array $stateHashes, bool $clearBaselineKnowledge = false): void
	{
		if ($stateHashes === []) {
			return;
		}

		$this->memberWrites = array_diff_key($this->memberWrites, $stateHashes);
		$removedAny = false;
		if ($this->baselineTarget !== null && isset($stateHashes[$this->baselineTarget->getStateHash()])) {
			$this->baselineTarget = null;
			$removedAny = true;
		}

		if ($this->target !== null && isset($stateHashes[$this->target->getStateHash()])) {
			$this->target = null;
			$removedAny = true;
		}

		if ($removedAny && $clearBaselineKnowledge) {
			$this->loadKnowledge = RelationLoadKnowledge::Unknown;
			$this->nestedCreate = false;
			$this->assigned = false;
		}
	}

	/**
	 * @internal
	 * @return Closure(): void
	 */
	public function checkpoint(): Closure
	{
		$baselineTarget = $this->baselineTarget;
		$target = $this->target;
		$loadKnowledge = $this->loadKnowledge;
		$assigned = $this->assigned;
		$nestedCreate = $this->nestedCreate;

		$memberWrites = $this->memberWrites;

		return function () use ($memberWrites, $baselineTarget, $target, $loadKnowledge, $assigned, $nestedCreate): void {
			$this->memberWrites = $memberWrites;
			$this->nestedCreate = $nestedCreate;
			$this->baselineTarget = $baselineTarget;
			$this->target = $target;
			$this->loadKnowledge = $loadKnowledge;
			$this->assigned = $assigned;
		};
	}
}
