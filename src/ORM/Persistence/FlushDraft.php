<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ArrayIterator;
use IteratorAggregate;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\Query\Condition\ConditionInterface;
use Traversable;

/**
 * Mutable pre-ordering draft of compiled planned writes exposed to flush plan transformers.
 *
 * @implements IteratorAggregate<int, PlannedWrite>
 */
final class FlushDraft implements IteratorAggregate
{
	/**
	 * @var array<int, array{
	 *   id: int,
	 *   write: PlannedWrite,
	 *   order: int,
	 *   hasRelationOrigin: bool,
	 *   before: list<RowTarget|int>,
	 *   after: list<RowTarget|int>,
	 *   rawAgreements: list<array{field: string, value: mixed}>,
	 *   originalWriteKeys: list<string>,
	 * }>
	 */
	private array $entries = [];

	private int $nextId = 0;

	/** @var array<string, true> */
	private array $suppressedRecordHashes = [];

	private function __construct(
		private readonly ChangeSet $changeSet,
		private int $nextOrder,
	) {
	}

	/**
	 * @internal
	 * @param list<array{
	 *   write: PlannedWrite,
	 *   order: int,
	 *   hasRelationOrigin: bool,
	 *   before: list<RowTarget|int>,
	 *   after: list<RowTarget|int>,
	 *   rawAgreements: list<array{field: string, value: mixed}>,
	 * }> $entries
	 */
	public static function create(ChangeSet $changeSet, array $entries, int $nextOrder): self
	{
		$draft = new self($changeSet, $nextOrder);

		foreach ($entries as $entry) {
			$id = $draft->nextId++;
			$draft->entries[$id] = [
				'id' => $id,
				'write' => $entry['write'],
				'order' => $entry['order'],
				'hasRelationOrigin' => $entry['hasRelationOrigin'],
				'before' => $entry['before'],
				'after' => $entry['after'],
				'rawAgreements' => $entry['rawAgreements'],
				'originalWriteKeys' => array_keys($entry['write']->values),
			];
		}

		return $draft;
	}

	public function getChangeSet(): ChangeSet
	{
		return $this->changeSet;
	}

	/**
	 * @return array<int, PlannedWrite>
	 */
	public function getWrites(): array
	{
		$writes = [];
		foreach ($this->entries as $id => $entry) {
			$writes[$id] = $entry['write'];
		}

		return $writes;
	}

	/**
	 * Iterates over a snapshot of the current draft entries so appended writes do not
	 * feed back into the active loop.
	 *
	 * @return Traversable<int, PlannedWrite>
	 */
	public function getIterator(): Traversable
	{
		return new ArrayIterator($this->getWrites());
	}

	public function isEmpty(): bool
	{
		return $this->entries === [];
	}

	public function has(int $id): bool
	{
		return isset($this->entries[$id]);
	}

	public function get(int $id): PlannedWrite
	{
		if (! isset($this->entries[$id])) {
			throw new InvalidCommandException(sprintf('Flush draft has no write with id %d.', $id));
		}

		return $this->entries[$id]['write'];
	}

	public function replace(int $id, PlannedWrite $write): void
	{
		if (! isset($this->entries[$id])) {
			throw new InvalidCommandException(sprintf('Flush draft has no write with id %d.', $id));
		}

		$entry = $this->entries[$id];
		$current = $entry['write'];

		if ($write->collection !== $current->collection) {
			throw new StateException(sprintf(
				"Replacement planned write cannot change collection from '%s' to '%s'.",
				$current->collection->getName(),
				$write->collection->getName(),
			));
		}

		if ($write->record !== $current->record) {
			throw new StateException(sprintf(
				"Replacement planned write for collection '%s' must target the same record snapshot.",
				$current->collection->getName(),
			));
		}

		if (! $this->sameIdentity($current->uniqueIdentity, $write->uniqueIdentity)) {
			throw new StateException(sprintf(
				"Replacement planned write for collection '%s' must preserve the original unique identity.",
				$current->collection->getName(),
			));
		}

		$this->assertCompatibleRecordLifecycle($write);

		foreach ($current->conditions as $condition) {
			if (! $this->containsCondition($write->conditions, $condition)) {
				throw new StateException(sprintf(
					"Replacement planned write for collection '%s' cannot remove existing guard conditions.",
					$current->collection->getName(),
				));
			}
		}

		if ($current->record !== null && $current->operation === $write->operation) {
			foreach ($entry['originalWriteKeys'] as $requiredField) {
				if (! array_key_exists($requiredField, $write->values)) {
					throw new StateException(sprintf(
						"Replacement planned write for '%s' cannot drop staged field '%s'.",
						$current->collection->getName(),
						$requiredField,
					));
				}
			}
		}

		$this->entries[$id]['write'] = $write;
	}

	public function remove(int $id): void
	{
		if (! isset($this->entries[$id])) {
			throw new InvalidCommandException(sprintf('Flush draft has no write with id %d.', $id));
		}

		$entry = $this->entries[$id];
		if ($entry['hasRelationOrigin']) {
			throw new StateException(sprintf(
				"Cannot remove planned write for collection '%s' because it was contributed by relation changes.",
				$entry['write']->collection->getName(),
			));
		}

		if ($entry['write']->record !== null) {
			$this->suppressedRecordHashes[$entry['write']->record->getStateHash()] = true;
		}

		unset($this->entries[$id]);
	}

	/**
	 * @param list<RowTarget|RecordSnapshot|int> $before
	 * @param list<RowTarget|RecordSnapshot|int> $after
	 */
	public function append(
		PlannedWrite $write,
		array $before = [],
		array $after = [],
	): int {
		$normalizedBefore = $this->normalizeOrderTargets($before, 'before');
		$normalizedAfter = $this->normalizeOrderTargets($after, 'after');

		if ($write->record !== null) {
			$hash = $write->record->getStateHash();
			if ($this->changeSet->getRecord($hash) !== $write->record) {
				throw new StateException(sprintf(
					"Cannot append planned write for collection '%s': target RecordSnapshot '%s' is not managed by the ChangeSet.",
					$write->collection->getName(),
					$hash,
				));
			}

			foreach ($this->entries as $entry) {
				if ($entry['write']->record === $write->record) {
					throw new StateException(sprintf(
						"Cannot append duplicate planned write for record '%s' in collection '%s'; use replace() instead.",
						$hash,
						$write->collection->getName(),
					));
				}
			}

			$this->assertCompatibleRecordLifecycle($write);
			unset($this->suppressedRecordHashes[$hash]);
		}

		$id = $this->nextId++;
		$this->entries[$id] = [
			'id' => $id,
			'write' => $write,
			'order' => $this->nextOrder++,
			'hasRelationOrigin' => false,
			'before' => $normalizedBefore,
			'after' => $normalizedAfter,
			'rawAgreements' => [],
			'originalWriteKeys' => array_keys($write->values),
		];

		return $id;
	}

	/**
	 * @internal
	 * @return array<int, array{
	 *   id: int,
	 *   write: PlannedWrite,
	 *   order: int,
	 *   hasRelationOrigin: bool,
	 *   before: list<RowTarget|int>,
	 *   after: list<RowTarget|int>,
	 *   rawAgreements: list<array{field: string, value: mixed}>,
	 *   originalWriteKeys: list<string>,
	 * }>
	 */
	public function getEntries(): array
	{
		return $this->entries;
	}

	/**
	 * @internal
	 * @return array<string, true>
	 */
	public function getSuppressedRecordHashes(): array
	{
		return $this->suppressedRecordHashes;
	}

	private function assertCompatibleRecordLifecycle(PlannedWrite $write): void
	{
		if ($write->record === null) {
			return;
		}

		if ($write->operation === RowEffectOperation::Insert && ! $write->record->isNew()) {
			throw new StateException(sprintf(
				"Cannot plan an insert for non-new record '%s' in collection '%s'.",
				$write->record->getStateHash(),
				$write->collection->getName(),
			));
		}

		if ($write->operation !== RowEffectOperation::Insert && $write->record->isNew()) {
			throw new StateException(sprintf(
				"Cannot plan %s for new record '%s' in collection '%s'.",
				$write->operation->value,
				$write->record->getStateHash(),
				$write->collection->getName(),
			));
		}
	}

	/**
	 * @param list<RowTarget|RecordSnapshot|int> $targets
	 * @return list<RowTarget|int>
	 */
	private function normalizeOrderTargets(array $targets, string $slot): array
	{
		$normalized = [];

		foreach ($targets as $target) {
			if ($target instanceof RowTarget) {
				$normalized[] = $target;

				continue;
			}

			if ($target instanceof RecordSnapshot) {
				$normalized[] = RowTarget::record($target);

				continue;
			}

			if (is_int($target)) {
				if (! isset($this->entries[$target])) {
					throw new InvalidCommandException(sprintf(
						"Flush draft %s constraint references unknown write id %d.",
						$slot,
						$target,
					));
				}
				$normalized[] = $target;

				continue;
			}

			throw new InvalidCommandException(sprintf(
				'Flush draft %s constraint targets must be RowTarget, RecordSnapshot, or draft write IDs.',
				$slot,
			));
		}

		return $normalized;
	}

	/**
	 * @param list<ConditionInterface> $conditions
	 */
	private function containsCondition(array $conditions, ConditionInterface $needle): bool
	{
		return in_array($needle, $conditions, true);
	}

	/**
	 * @param array<string, mixed> $left
	 * @param array<string, mixed> $right
	 */
	private function sameIdentity(array $left, array $right): bool
	{
		if (count($left) !== count($right)) {
			return false;
		}

		foreach ($left as $field => $leftValue) {
			if (! array_key_exists($field, $right)) {
				return false;
			}

			$rightValue = $right[$field];
			if ($leftValue instanceof ValueRef && $rightValue instanceof ValueRef) {
				if (! $leftValue->equals($rightValue)) {
					return false;
				}

				continue;
			}

			if ($leftValue !== $rightValue) {
				return false;
			}
		}

		return true;
	}
}
