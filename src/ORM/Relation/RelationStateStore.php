<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use Closure;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\ORM\CheckpointableInterface;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordState;

final class RelationStateStore implements CheckpointableInterface
{
	/** @var array<string, RelationStateInterface> */
	private array $states = [];

	/** @var array<string, array{owner: string, relation: string, target: RecordState}> */
	private array $relatedWrites = [];

	public function add(RelationStateInterface $state): void
	{
		$key = $this->key($state->getOwner(), $state->getRelationName());
		if (isset($this->states[$key])) {
			if ($this->states[$key] === $state) {
				return;
			}

			throw new StateException(sprintf(
				"Relation '%s' is already tracked with a different relation state.",
				$state->getRelationName()
			));
		}

		$this->states[$key] = $state;
	}

	public function has(RecordState $owner, string $relationName): bool
	{
		return array_key_exists($this->key($owner, $relationName), $this->states);
	}

	public function get(RecordState $owner, string $relationName): ?RelationStateInterface
	{
		return $this->states[$this->key($owner, $relationName)] ?? null;
	}

	/**
	 * Return the existing relation state or create one matching $cardinality.
	 *
	 * @throws StateException when a tracked state has incompatible cardinality
	 */
	public function getOrCreate(
		RecordState $owner,
		string $relationName,
		RelationCardinality $cardinality,
	): ToManyRelationState|ToOneRelationState {
		return $cardinality->isMany()
			? $this->getOrCreateMany($owner, $relationName)
			: $this->getOrCreateOne($owner, $relationName);
	}

	/**
	 * Return the existing to-many relation state or create an unloaded one.
	 *
	 * @throws StateException when a tracked state has incompatible cardinality
	 */
	public function getOrCreateMany(
		RecordState $owner,
		string $relationName,
	): ToManyRelationState {
		$existing = $this->get($owner, $relationName);
		if ($existing === null) {
			$state = new ToManyRelationState($owner, $relationName);
			$this->add($state);

			return $state;
		}

		if (! $existing instanceof ToManyRelationState) {
			throw $this->incompatibleCardinality($relationName);
		}

		return $existing;
	}

	/**
	 * Return the existing to-one relation state or create one.
	 *
	 * @throws StateException when a tracked state has incompatible cardinality
	 */
	public function getOrCreateOne(
		RecordState $owner,
		string $relationName,
	): ToOneRelationState {
		$existing = $this->get($owner, $relationName);
		if ($existing === null) {
			$state = new ToOneRelationState($owner, $relationName);
			$this->add($state);

			return $state;
		}

		if (! $existing instanceof ToOneRelationState) {
			throw $this->incompatibleCardinality($relationName);
		}

		return $existing;
	}

	public function remove(RecordState $owner, string $relationName): void
	{
		unset($this->states[$this->key($owner, $relationName)]);
	}

	public function clear(): void
	{
		$this->states = [];
		$this->clearRelatedWrites();
	}

	/** @internal Use the relation editor to verify membership before registering a write. */
	public function includeWrite(RecordState $owner, string $relation, RecordState $target): void
	{
		$hash = $target->getStateHash();
		$write = ['owner' => $owner->getStateHash(), 'relation' => $relation, 'target' => $target];
		if (isset($this->relatedWrites[$hash]) && $this->relatedWrites[$hash] !== $write) {
			throw new StateException('A related write must have a single owner and relation in a flush.');
		}

		$this->relatedWrites[$hash] = $write;
	}

	/** @return array<string, array<string, array<string, RecordState>>> */
	public function getRelatedWrites(): array
	{
		$writes = [];
		foreach ($this->relatedWrites as $hash => $write) {
			$writes[$write['owner']][$write['relation']][$hash] = $write['target'];
		}

		return $writes;
	}

	/** @internal */
	public function clearRelatedWrites(): void
	{
		$this->relatedWrites = [];
	}

	/** @return list<RelationStateInterface> */
	public function getAll(): array
	{
		return array_values($this->states);
	}

	/** @return list<RelationStateInterface> */
	public function getChanged(): array
	{
		return array_values(array_filter(
			$this->states,
			static fn (RelationStateInterface $state): bool => $state->hasChanges()
		));
	}

	private function incompatibleCardinality(string $relationName): StateException
	{
		return new StateException(sprintf(
			"Relation '%s' is already tracked with incompatible cardinality.",
			$relationName,
		));
	}

	private function key(RecordState $owner, string $relationName): string
	{
		if (trim($relationName) === '') {
			throw new StateException('Relation name cannot be empty.');
		}

		return $owner->getStateHash() . "\0" . $relationName;
	}

	/**
	 * @internal
	 * @return Closure(): void
	 */
	public function checkpoint(): Closure
	{
		$states = $this->states;
		$relatedWrites = $this->relatedWrites;
		$restorers = [];
		foreach ($states as $state) {
			if ($state instanceof CheckpointableInterface) {
				$restorers[] = $state->checkpoint();
			}
		}

		return function () use ($states, $relatedWrites, $restorers): void {
			foreach ($restorers as $restore) {
				$restore();
			}
			$this->states = $states;
			$this->relatedWrites = $relatedWrites;
		};
	}
}
