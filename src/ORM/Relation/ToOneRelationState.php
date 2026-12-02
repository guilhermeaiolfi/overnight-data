<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\Schema\RepresentationSchema;

final class ToOneRelationState implements RelationStateInterface
{
	private ?RecordState $baselineTarget;
	private ?RecordState $target;
	private bool $baselineKnown;
	private bool $assigned = false;

	public function __construct(
		private readonly RecordState $owner,
		private readonly string $relationName,
		private readonly RepresentationSchema $relatedSchema,
		?RecordState $target = null,
		?bool $baselineKnown = null,
	) {
		if (trim($relationName) === '') {
			throw new StateException('To-one relation name cannot be empty.');
		}

		$this->baselineTarget = $target;
		$this->target = $target;
		$this->baselineKnown = $baselineKnown ?? ($target !== null || $owner->isNew());
	}

	public static function known(
		RecordState $owner,
		string $relationName,
		RepresentationSchema $relatedSchema,
		?RecordState $target = null,
	): self {
		return new self($owner, $relationName, $relatedSchema, $target, true);
	}

	public function getOwner(): RecordState
	{
		return $this->owner;
	}

	public function getRelationName(): string
	{
		return $this->relationName;
	}

	public function getRelatedSchema(): RepresentationSchema
	{
		return $this->relatedSchema;
	}

	public function getTarget(): ?RecordState
	{
		return $this->target;
	}

	public function getBaselineTarget(): ?RecordState
	{
		return $this->baselineTarget;
	}

	public function isUnloaded(): bool
	{
		return ! $this->baselineKnown;
	}

	public function isBaselineKnown(): bool
	{
		return $this->baselineKnown;
	}

	public function set(?RecordState $target): void
	{
		if (($this->baselineKnown || $this->assigned) && RelationMemberIdentity::same($this->target, $target)) {
			return;
		}

		$this->target = $target;
		$this->assigned = true;
	}

	public function mergeLoadedBaseline(?RecordState $target, bool $known): void
	{
		$hasPendingEdit = $this->hasChanges();
		if (! $known || ($this->baselineKnown && $hasPendingEdit)) {
			return;
		}

		$this->baselineTarget = $target;
		$this->baselineKnown = true;
		if (! $hasPendingEdit) {
			$this->target = $target;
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
		return $this->baselineKnown
			? ! RelationMemberIdentity::same($this->baselineTarget, $this->target)
			: $this->assigned;
	}

	public function clearChanges(): void
	{
		$this->baselineTarget = $this->target;
		if ($this->assigned) {
			$this->baselineKnown = true;
		}
		$this->assigned = false;
	}

	/**
	 * @internal
	 *
	 * @return array{
	 *     baselineTarget: RecordState|null,
	 *     target: RecordState|null,
	 *     baselineKnown: bool,
	 *     assigned: bool,
	 * }
	 */
	public function createSnapshot(): array
	{
		return [
			'baselineTarget' => $this->baselineTarget,
			'target' => $this->target,
			'baselineKnown' => $this->baselineKnown,
			'assigned' => $this->assigned,
		];
	}

	/**
	 * @internal
	 *
	 * @param array{
	 *     baselineTarget: RecordState|null,
	 *     target: RecordState|null,
	 *     baselineKnown: bool,
	 *     assigned: bool,
	 * } $snapshot
	 */
	public function restoreSnapshot(array $snapshot): void
	{
		$this->baselineTarget = $snapshot['baselineTarget'];
		$this->target = $snapshot['target'];
		$this->baselineKnown = $snapshot['baselineKnown'];
		$this->assigned = $snapshot['assigned'];
	}
}
