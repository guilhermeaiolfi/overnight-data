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
 * Mutable pre-ordering draft of compiled row effects exposed to flush plan transformers.
 *
 * @implements IteratorAggregate<int, RowEffect>
 */
final class FlushDraft implements IteratorAggregate
{
	/**
	 * @var array<int, array{
	 *   id: int,
	 *   write: RowEffect,
	 *   order: int,
	 *   hasRelationOrigin: bool,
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
	 *   write: RowEffect,
	 *   order: int,
	 *   hasRelationOrigin: bool,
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
	 * @return array<int, RowEffect>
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
	 * @return Traversable<int, RowEffect>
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

	public function get(int $id): RowEffect
	{
		if (! isset($this->entries[$id])) {
			throw new InvalidCommandException(sprintf('Flush draft has no write with id %d.', $id));
		}

		return $this->entries[$id]['write'];
	}

	public function replace(int $id, RowEffect $write): void
	{
		if (! isset($this->entries[$id])) {
			throw new InvalidCommandException(sprintf('Flush draft has no write with id %d.', $id));
		}

		$entry = $this->entries[$id];
		$current = $entry['write'];

		if ($write->collection !== $current->collection) {
			throw new StateException(sprintf(
				"Replacement row effect cannot change collection from '%s' to '%s'.",
				$current->collection->getName(),
				$write->collection->getName(),
			));
		}

		if ($write->record !== $current->record) {
			throw new StateException(sprintf(
				"Replacement row effect for collection '%s' must target the same record snapshot.",
				$current->collection->getName(),
			));
		}

		if (! $this->sameIdentity($current->uniqueIdentity, $write->uniqueIdentity)) {
			throw new StateException(sprintf(
				"Replacement row effect for collection '%s' must preserve the original unique identity.",
				$current->collection->getName(),
			));
		}

		$write->assertExecutableTarget();
		$this->assertCompatibleRecordLifecycle($write, $id);
		$this->assertValidOrderReferences($write);

		foreach ($current->conditions as $condition) {
			if (! $this->containsCondition($write->conditions, $condition)) {
				throw new StateException(sprintf(
					"Replacement row effect for collection '%s' cannot remove existing guard conditions.",
					$current->collection->getName(),
				));
			}
		}

		if ($current->record !== null && $current->operation === $write->operation) {
			foreach ($entry['originalWriteKeys'] as $requiredField) {
				if (! array_key_exists($requiredField, $write->values)) {
					throw new StateException(sprintf(
						"Replacement row effect for '%s' cannot drop staged field '%s'.",
						$current->collection->getName(),
						$requiredField,
					));
				}
			}
		}

		$this->entries[$id]['write'] = $this->mergeReplacementMetadata($current, $write);
	}

	public function remove(int $id): void
	{
		if (! isset($this->entries[$id])) {
			throw new InvalidCommandException(sprintf('Flush draft has no write with id %d.', $id));
		}

		$entry = $this->entries[$id];
		if ($entry['hasRelationOrigin']) {
			throw new StateException(sprintf(
				"Cannot remove row effect for collection '%s' because it was contributed by relation changes.",
				$entry['write']->collection->getName(),
			));
		}

		unset($this->entries[$id]);

		if ($entry['write']->record !== null) {
			$hasRemaining = false;
			foreach ($this->entries as $remaining) {
				if ($remaining['write']->record === $entry['write']->record) {
					$hasRemaining = true;

					break;
				}
			}
			if (! $hasRemaining) {
				$this->suppressedRecordHashes[$entry['write']->record->getStateHash()] = true;
			}
		}
	}

	public function append(RowEffect $write): int
	{
		$this->assertValidOrderReferences($write);

		if ($write->record !== null) {
			$hash = $write->record->getStateHash();
			if ($this->changeSet->getRecord($hash) !== $write->record) {
				throw new StateException(sprintf(
					"Cannot append row effect for collection '%s': target RecordSnapshot '%s' is not managed by the ChangeSet.",
					$write->collection->getName(),
					$hash,
				));
			}

			$this->assertCompatibleRecordLifecycle($write);
			if (! ($write->record->isNew() && $this->hasInsertFor($write->record))) {
				$write->assertExecutableTarget();
			}
			unset($this->suppressedRecordHashes[$hash]);
		} else {
			$write->assertExecutableTarget();
		}

		if ($write->origins === []) {
			$fieldOrigins = $write->fieldOrigins;
			foreach (array_keys($write->values) as $field) {
				$fieldOrigins[(string) $field] ??= 'transform';
			}

			$write = new RowEffect(
				$write->operation,
				$write->target,
				$write->values,
				$write->conditions,
				$write->expectedAffectedRows,
				$write->getFieldSource(),
				$write->after,
				$write->before,
				$write->valueAgreements,
				['transform'],
				$fieldOrigins,
				$write->removesRecord,
			);
		}

		$id = $this->nextId++;
		$this->entries[$id] = [
			'id' => $id,
			'write' => $write,
			'order' => $this->nextOrder++,
			'hasRelationOrigin' => false,
			'originalWriteKeys' => array_keys($write->values),
		];

		return $id;
	}

	/**
	 * @internal
	 * @return array<int, array{
	 *   id: int,
	 *   write: RowEffect,
	 *   order: int,
	 *   hasRelationOrigin: bool,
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

	private function mergeReplacementMetadata(RowEffect $current, RowEffect $replacement): RowEffect
	{
		$before = $this->mergeOrderTargets($current->before, $replacement->before);
		$after = $this->mergeOrderTargets($current->after, $replacement->after);
		$valueAgreements = $this->mergeValueAgreements($current->valueAgreements, $replacement->valueAgreements);
		$origins = array_values(array_unique([
			...$current->origins,
			...($replacement->origins !== [] ? $replacement->origins : ['transform']),
		]));

		$fieldOrigins = $current->fieldOrigins;
		foreach ($replacement->values as $field => $val) {
			$fieldKey = (string) $field;
			if (isset($replacement->fieldOrigins[$fieldKey])) {
				$fieldOrigins[$fieldKey] = $replacement->fieldOrigins[$fieldKey];
			} elseif (! array_key_exists($fieldKey, $current->values) || $current->values[$fieldKey] !== $val || ! isset($fieldOrigins[$fieldKey])) {
				$fieldOrigins[$fieldKey] = 'transform';
			}
		}

		$fieldSource = $replacement->conditions === $current->conditions
			? $current->getFieldSource()
			: $replacement->getFieldSource();

		if (
			$before === $replacement->before
			&& $after === $replacement->after
			&& $valueAgreements === $replacement->valueAgreements
			&& $origins === $replacement->origins
			&& $fieldOrigins === $replacement->fieldOrigins
			&& $fieldSource === $replacement->getFieldSource()
		) {
			return $replacement;
		}

		return new RowEffect(
			$replacement->operation,
			$replacement->target,
			$replacement->values,
			$replacement->conditions,
			$replacement->expectedAffectedRows,
			$fieldSource,
			$after,
			$before,
			$valueAgreements,
			$origins,
			$fieldOrigins,
			$replacement->removesRecord,
		);
	}

	private function assertCompatibleRecordLifecycle(RowEffect $write, ?int $excludeId = null): void
	{
		if ($write->record === null) {
			return;
		}

		if ($write->operation === RowEffectOperation::Insert) {
			if (! $write->record->isNew()) {
				throw new StateException(sprintf(
					"Cannot plan an insert for non-new record '%s' in collection '%s'.",
					$write->record->getStateHash(),
					$write->collection->getName(),
				));
			}

			if ($this->hasInsertFor($write->record, $excludeId)) {
				throw new StateException(sprintf(
					"Cannot plan duplicate insert for record '%s' in collection '%s'; use replace() or an anonymous target instead.",
					$write->record->getStateHash(),
					$write->collection->getName(),
				));
			}

			return;
		}

		if ($write->record->isNew() && ! $this->hasInsertFor($write->record, $excludeId)) {
			throw new StateException(sprintf(
				"Cannot plan %s for new record '%s' in collection '%s'.",
				$write->operation->value,
				$write->record->getStateHash(),
				$write->collection->getName(),
			));
		}
	}

	private function hasInsertFor(RecordSnapshot $record, ?int $excludeId = null): bool
	{
		foreach ($this->entries as $id => $entry) {
			if ($id === $excludeId) {
				continue;
			}
			if ($entry['write']->record === $record && $entry['write']->operation === RowEffectOperation::Insert) {
				return true;
			}
		}

		return false;
	}

	private function assertValidOrderReferences(RowEffect $write): void
	{
		foreach ([['before', $write->before], ['after', $write->after]] as [$slot, $targets]) {
			foreach ($targets as $target) {
				if (is_int($target) && ! isset($this->entries[$target])) {
					throw new InvalidCommandException(sprintf(
						'Flush draft %s constraint references unknown write id %d.',
						$slot,
						$target,
					));
				}
			}
		}
	}

	/**
	 * @param list<RowTarget|int> $existing
	 * @param list<RowTarget|int> $incoming
	 * @return list<RowTarget|int>
	 */
	private function mergeOrderTargets(array $existing, array $incoming): array
	{
		$merged = $existing;

		foreach ($incoming as $candidate) {
			$duplicate = false;
			foreach ($merged as $item) {
				if ($item === $candidate) {
					$duplicate = true;

					break;
				}

				if (
					$item instanceof RowTarget
					&& $candidate instanceof RowTarget
					&& $item->isRecord()
					&& $candidate->isRecord()
					&& $item->getRecord() === $candidate->getRecord()
				) {
					$duplicate = true;

					break;
				}
			}

			if (! $duplicate) {
				$merged[] = $candidate;
			}
		}

		return $merged;
	}

	/**
	 * @param list<array{field: string, value: mixed}> $existing
	 * @param list<array{field: string, value: mixed}> $incoming
	 * @return list<array{field: string, value: mixed}>
	 */
	private function mergeValueAgreements(array $existing, array $incoming): array
	{
		$merged = $existing;

		foreach ($incoming as $candidate) {
			$duplicate = false;
			foreach ($merged as $item) {
				if ($item['field'] !== $candidate['field']) {
					continue;
				}

				$left = $item['value'];
				$right = $candidate['value'];
				if ($left instanceof ValueRef && $right instanceof ValueRef) {
					if ($left->equals($right)) {
						$duplicate = true;

						break;
					}
				} elseif ($left === $right) {
					$duplicate = true;

					break;
				}
			}

			if (! $duplicate) {
				$merged[] = $candidate;
			}
		}

		return $merged;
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
