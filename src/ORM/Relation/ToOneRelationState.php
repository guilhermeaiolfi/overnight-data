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
	private bool $explicitlyEdited = false;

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
		$this->baselineKnown = $baselineKnown ?? ($target !== null);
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

	public function isExplicitlyEdited(): bool
	{
		return $this->explicitlyEdited;
	}

	public function markExplicitlyEdited(): void
	{
		$this->explicitlyEdited = true;
	}

	public function set(?RecordState $target): void
	{
		if ($this->baselineKnown) {
			if (RelationMemberIdentity::same($this->target, $target)) {
				return;
			}
		} elseif ($this->assigned && RelationMemberIdentity::same($this->target, $target)) {
			return;
		}

		$this->target = $target;
		$this->assigned = true;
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
		if ($this->baselineKnown) {
			return ! RelationMemberIdentity::same($this->baselineTarget, $this->target);
		}

		if (! $this->assigned) {
			return false;
		}

		if ($this->owner->isNew()) {
			return $this->target !== null;
		}

		return true;
	}

	public function clearChanges(): void
	{
		$this->baselineTarget = $this->target;
		if ($this->assigned || $this->owner->isNew()) {
			$this->baselineKnown = true;
		}
		$this->assigned = false;
	}

	public function seedBaseline(?RecordState $target): void
	{
		if ($this->hasChanges() || $this->explicitlyEdited) {
			throw new StateException(sprintf(
				"Cannot set baseline on relation '%s' of collection '%s' after edits have already been recorded.",
				$this->relationName,
				$this->owner->getCollection()->getName(),
			));
		}

		$this->baselineTarget = $target;
		$this->target = $target;
		$this->baselineKnown = true;
		$this->assigned = false;
	}

	/**
	 * @internal
	 * @return array{
	 *     baselineTarget: RecordState|null,
	 *     target: RecordState|null,
	 *     baselineKnown: bool,
	 *     assigned: bool,
	 *     explicitlyEdited: bool,
	 * }
	 */
	public function createSnapshot(): array
	{
		return [
			'baselineTarget' => $this->baselineTarget,
			'target' => $this->target,
			'baselineKnown' => $this->baselineKnown,
			'assigned' => $this->assigned,
			'explicitlyEdited' => $this->explicitlyEdited,
		];
	}

	/**
	 * @internal
	 * @param array{
	 *     baselineTarget: RecordState|null,
	 *     target: RecordState|null,
	 *     baselineKnown: bool,
	 *     assigned: bool,
	 *     explicitlyEdited: bool,
	 * } $snapshot
	 */
	public function restoreSnapshot(array $snapshot): void
	{
		$this->baselineTarget = $snapshot['baselineTarget'];
		$this->target = $snapshot['target'];
		$this->baselineKnown = $snapshot['baselineKnown'];
		$this->assigned = $snapshot['assigned'];
		$this->explicitlyEdited = $snapshot['explicitlyEdited'];
	}
}
