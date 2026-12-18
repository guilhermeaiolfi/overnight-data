<?php

declare(strict_types=1);

namespace ON\Data\Operation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\Persistence\MemberWriteGuard;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlanner;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Session;

/** @internal Collect only this flush's explicit member edits, after DTO synchronization. */
final class MemberWriteBatch
{
	/** @var list<ToManyRelationState|ToOneRelationState> */
	private array $states = [];
	/** @var array<string, list<ToManyRelationState|ToOneRelationState>> */
	private array $guards = [];

	public function __construct(Session $session)
	{
		foreach ($session->getRelations()->getAll() as $state) {
			if (($state instanceof ToManyRelationState || $state instanceof ToOneRelationState) && $state->getMemberWrites() !== []) {
				$this->states[] = $state;
			}
		}
	}

	public function isEmpty(): bool
	{
		return $this->states === [];
	}

	/** @return array<string, array<string, array<string, RecordState>>> */
	public function stage(): array
	{
		$links = $patches = [];
		foreach ($this->states as $state) {
			$owner = $state->getOwner();
			$name = $state->getRelationName();
			foreach ($state->getMemberWrites() as $id => [$target, $patch]) {
				$current = $state instanceof ToManyRelationState ? $state->contains($target) : $state->getTarget() === $target;
				if (! $current || $owner->isRemoved() || ! $target->isClean()) {
					throw new StateException("Cannot combine a member write on '$name' with a direct edit or removal.");
				}
				if (isset($patches[$id])) {
					$previous = $patches[$id][1];
					if ($patch === null || $previous === null) {
						throw new SyncException("Conflicting member deletion on '$name'.");
					}
					foreach ($patch as $field => $value) {
						if (array_key_exists($field, $previous) && $previous[$field] !== $value) {
							throw new SyncException("Conflicting member writes on '$name.$field'.");
						}
					}
					$patch += $previous;
				}
				$patches[$id] = [$target, $patch];
				$links[$owner->getStateHash()][$name][$id] = $target;
				$existing = $state instanceof ToManyRelationState ? $state->hasBaselineItem($target) : $state->getBaselineTarget() === $target;
				if ($existing) {
					$this->guards[$id][] = $state;
				}
			}
		}
		foreach ($patches as [$target, $patch]) {
			if ($patch === null) {
				$target->markRemoved();
			} else {
				$target->setValues($patch);
			}
		}

		return $links;
	}

	public function guard(FlushDraft $draft, int $id): void
	{
		$effect = $draft->get($id);
		$hash = $effect->record?->getStateHash();
		foreach ($this->guards[$hash] ?? [] as $state) {
			$owner = $draft->getChangeSet()->getRecord($state->getOwner()->getStateHash());
			if ($owner === null) {
				throw new StateException('Missing owner for related write.');
			}
			$relation = $owner->getCollection()->getRelation($state->getRelationName());
			$planner = RelationPersistencePlanner::resolvePlanner($relation);
			if ($planner instanceof MemberWriteGuard) {
				$effect = $planner->guardMemberWrite($effect, $relation, $owner);
				$draft->replace($id, $effect);
			}
		}
	}

	public function committed(): void
	{
		foreach ($this->states as $state) {
			$state->clearMemberWrites();
		}
	}
}
