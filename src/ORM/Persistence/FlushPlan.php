<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ArrayIterator;
use IteratorAggregate;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\ValueRef;
use Traversable;

/**
 * Single write plan for a flush: mutable while planning and sealed before execution.
 *
 * @implements IteratorAggregate<int, RowEffect>
 */
final class FlushPlan implements IteratorAggregate
{
	/**
	 * @var array<int, array{
	 *   id: int,
	 *   write: RowEffect,
	 *   order: int,
	 *   fromRelation: bool,
	 *   fromNewRecordInsert: bool,
	 *   originalWriteKeys: list<string>,
	 * }>
	 */
	private array $entries = [];
	private int $nextId = 0;
	private int $nextOrder = 0;
	/** @var array<string, true> */
	private array $suppressedRecordHashes = [];
	private bool $sealed = false;
	/** @var list<RowEffect> */
	private array $sealedWrites = [];
	/** @var list<string> */
	private array $keylessRemovals = [];
	/** @var list<string> */
	private array $noOpCleanRecords = [];
	/** @var list<string> */
	private array $suppressedRecords = [];

	public function __construct(
		private readonly ChangeSet $changeSet,
	) {
	}

	/**
	 * @param list<RowEffect> $writes
	 * @param list<string> $keylessRemovals
	 * @param list<string> $noOpCleanRecords
	 * @param list<string> $suppressedRecords
	 */
	public static function sealed(
		ChangeSet $changeSet,
		array $writes = [],
		array $keylessRemovals = [],
		array $noOpCleanRecords = [],
		array $suppressedRecords = [],
	): self {
		$plan = new self($changeSet);
		$plan->seal($writes, $keylessRemovals, $noOpCleanRecords, $suppressedRecords);

		return $plan;
	}

	public function getChangeSet(): ChangeSet
	{
		return $this->changeSet;
	}

	public function isSealed(): bool
	{
		return $this->sealed;
	}

	public function isEmpty(): bool
	{
		return $this->sealed ? $this->sealedWrites === [] : $this->entries === [];
	}

	public function has(int $id): bool
	{
		return $this->sealed ? isset($this->sealedWrites[$id]) : isset($this->entries[$id]);
	}

	public function get(int $id): RowEffect
	{
		$write = $this->sealed ? ($this->sealedWrites[$id] ?? null) : ($this->entries[$id]['write'] ?? null);
		if ($write === null) {
			throw new InvalidCommandException(sprintf('Flush plan has no write with id %d.', $id));
		}

		return $write;
	}

	/**
	 * Keyed by write id while planning; sequential execution-order list once sealed.
	 *
	 * @return array<int, RowEffect>
	 */
	public function getWrites(): array
	{
		if ($this->sealed) {
			return $this->sealedWrites;
		}

		return array_map(static fn (array $entry): RowEffect => $entry['write'], $this->entries);
	}

	/**
	 * Iterates over a snapshot of current writes so additions do not feed back into the loop.
	 *
	 * @return Traversable<int, RowEffect>
	 */
	public function getIterator(): Traversable
	{
		return new ArrayIterator($this->getWrites());
	}

	public function add(RowEffect $write): int
	{
		$this->assertMutable();
		$this->assertValidOrderReferences($write);

		if ($write->record !== null) {
			$hash = $write->record->getStateHash();
			if ($this->changeSet->getRecord($hash) !== $write->record) {
				throw new StateException(sprintf(
					"Cannot add row effect for collection '%s': target RecordSnapshot '%s' is not managed by the ChangeSet.",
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
				$write->relationOwnerHash,
			);
		}

		$id = $this->nextId++;
		$this->entries[$id] = [
			'id' => $id,
			'write' => $write,
			'order' => $this->nextOrder++,
			'fromRelation' => false,
			'fromNewRecordInsert' => false,
			'originalWriteKeys' => array_keys($write->values),
		];

		return $id;
	}

	public function replace(int $id, RowEffect $write): void
	{
		$this->assertMutable();
		$entry = $this->entries[$id] ?? throw new InvalidCommandException(sprintf('Flush plan has no write with id %d.', $id));
		$current = $entry['write'];

		if ($write->collection !== $current->collection) {
			throw new StateException(sprintf("Replacement row effect cannot change collection from '%s' to '%s'.", $current->collection->getName(), $write->collection->getName()));
		}
		if ($write->record !== $current->record) {
			throw new StateException(sprintf("Replacement row effect for collection '%s' must target the same record snapshot.", $current->collection->getName()));
		}
		if (! $this->sameIdentity($current->uniqueIdentity, $write->uniqueIdentity)) {
			throw new StateException(sprintf("Replacement row effect for collection '%s' must preserve the original unique identity.", $current->collection->getName()));
		}

		if (! ($write->record !== null && $write->record->isNew() && $this->hasInsertFor($write->record, $id))) {
			$write->assertExecutableTarget();
		}
		$this->assertCompatibleRecordLifecycle($write, $id);
		$this->assertValidOrderReferences($write);

		foreach ($current->conditions as $condition) {
			if (! in_array($condition, $write->conditions, true)) {
				throw new StateException(sprintf("Replacement row effect for collection '%s' cannot remove existing guard conditions.", $current->collection->getName()));
			}
		}

		if ($current->record !== null && $current->operation === $write->operation) {
			foreach ($entry['originalWriteKeys'] as $requiredField) {
				if (! array_key_exists($requiredField, $write->values)) {
					throw new StateException(sprintf("Replacement row effect for '%s' cannot drop staged field '%s'.", $current->collection->getName(), $requiredField));
				}
			}
		}

		$this->entries[$id]['write'] = $this->mergeReplacementMetadata($current, $write);
	}

	public function remove(int $id): void
	{
		$this->assertMutable();
		$entry = $this->entries[$id] ?? throw new InvalidCommandException(sprintf('Flush plan has no write with id %d.', $id));
		if ($entry['fromRelation']) {
			throw new StateException(sprintf("Cannot remove row effect for collection '%s' because it was contributed by relation changes.", $entry['write']->collection->getName()));
		}

		unset($this->entries[$id]);

		if ($entry['write']->record !== null) {
			foreach ($this->entries as $remaining) {
				if ($remaining['write']->record === $entry['write']->record) {
					return;
				}
			}
			$this->suppressedRecordHashes[$entry['write']->record->getStateHash()] = true;
		}
	}

	/** @internal */
	public function addInitial(RowEffect $write, int $order, bool $fromRelation, bool $fromNewRecordInsert = false): int
	{
		$this->assertMutable();
		$id = $this->nextId++;
		$this->nextOrder = max($this->nextOrder, $order + 1);
		$this->entries[$id] = [
			'id' => $id,
			'write' => $write,
			'order' => $order,
			'fromRelation' => $fromRelation,
			'fromNewRecordInsert' => $fromNewRecordInsert,
			'originalWriteKeys' => array_keys($write->values),
		];

		return $id;
	}

	/** @internal */
	public function replaceInitial(int $id, RowEffect $write, bool $markFromRelation = false): void
	{
		$this->assertMutable();
		$this->entries[$id]['write'] = $write;
		$this->entries[$id]['originalWriteKeys'] = array_keys($write->values);
		if ($markFromRelation) {
			$this->entries[$id]['fromRelation'] = true;
		}
	}

	/**
	 * @internal
	 * @return array<int, array{id: int, write: RowEffect, order: int, fromRelation: bool, fromNewRecordInsert: bool, originalWriteKeys: list<string>}>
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

	/**
	 * @internal
	 * @param list<RowEffect> $orderedWrites
	 * @param list<string> $keylessRemovals
	 * @param list<string> $noOpCleanRecords
	 * @param list<string> $suppressedRecords
	 */
	public function seal(array $orderedWrites, array $keylessRemovals = [], array $noOpCleanRecords = [], array $suppressedRecords = []): void
	{
		$this->assertMutable();
		$this->sealed = true;
		$this->sealedWrites = array_values($orderedWrites);
		$this->keylessRemovals = array_values($keylessRemovals);
		$this->noOpCleanRecords = array_values($noOpCleanRecords);
		$this->suppressedRecords = array_values($suppressedRecords);
		$this->entries = [];
	}

	/** @internal @return list<string> */
	public function getKeylessRemovals(): array
	{
		return $this->keylessRemovals;
	}

	/** @internal @return list<string> */
	public function getNoOpCleanRecords(): array
	{
		return $this->noOpCleanRecords;
	}

	/** @internal @return list<string> */
	public function getSuppressedRecords(): array
	{
		return $this->suppressedRecords;
	}

	private function assertMutable(): void
	{
		if ($this->sealed) {
			throw new StateException('Cannot modify a sealed FlushPlan.');
		}
	}

	private function mergeReplacementMetadata(RowEffect $current, RowEffect $replacement): RowEffect
	{
		$before = $this->mergeOrderTargets($current->before, $replacement->before);
		$after = $this->mergeOrderTargets($current->after, $replacement->after);
		$agreements = $this->mergeValueAgreements($current->valueAgreements, $replacement->valueAgreements);
		$origins = array_values(array_unique([...$current->origins, ...($replacement->origins !== [] ? $replacement->origins : ['transform'])]));

		$fieldOrigins = $current->fieldOrigins;
		foreach ($replacement->values as $field => $val) {
			$key = (string) $field;
			if (isset($replacement->fieldOrigins[$key])) {
				$fieldOrigins[$key] = $replacement->fieldOrigins[$key];
			} elseif (! array_key_exists($key, $current->values) || $current->values[$key] !== $val || ! isset($fieldOrigins[$key])) {
				$fieldOrigins[$key] = 'transform';
			}
		}

		$fieldSource = $replacement->conditions === $current->conditions ? $current->getFieldSource() : $replacement->getFieldSource();

		return new RowEffect(
			$replacement->operation,
			$replacement->target,
			$replacement->values,
			$replacement->conditions,
			$replacement->expectedAffectedRows,
			$fieldSource,
			$after,
			$before,
			$agreements,
			$origins,
			$fieldOrigins,
			$replacement->removesRecord,
			$replacement->relationOwnerHash ?? $current->relationOwnerHash,
		);
	}

	private function assertCompatibleRecordLifecycle(RowEffect $write, ?int $excludeId = null): void
	{
		if ($write->record === null) {
			return;
		}
		if ($write->operation === RowEffectOperation::Insert) {
			if (! $write->record->isNew()) {
				throw new StateException(sprintf("Cannot plan an insert for non-new record '%s' in collection '%s'.", $write->record->getStateHash(), $write->collection->getName()));
			}
			if ($this->hasInsertFor($write->record, $excludeId)) {
				throw new StateException(sprintf("Cannot plan duplicate insert for record '%s' in collection '%s'; use replace() or an anonymous target instead.", $write->record->getStateHash(), $write->collection->getName()));
			}

			return;
		}
		if ($write->record->isNew() && ! $this->hasInsertFor($write->record, $excludeId)) {
			throw new StateException(sprintf("Cannot plan %s for new record '%s' in collection '%s'.", $write->operation->value, $write->record->getStateHash(), $write->collection->getName()));
		}
	}

	private function hasInsertFor(RecordSnapshot $record, ?int $excludeId = null): bool
	{
		foreach ($this->entries as $id => $entry) {
			if ($id !== $excludeId && $entry['write']->record === $record && $entry['write']->operation === RowEffectOperation::Insert) {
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
					throw new InvalidCommandException(sprintf('Flush plan %s constraint references unknown write id %d.', $slot, $target));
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
			foreach ($merged as $item) {
				if ($item === $candidate || ($item instanceof RowTarget && $candidate instanceof RowTarget && $item->isRecord() && $candidate->isRecord() && $item->getRecord() === $candidate->getRecord())) {
					continue 2;
				}
			}
			$merged[] = $candidate;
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
			foreach ($merged as $item) {
				if ($item['field'] === $candidate['field'] && $this->sameValue($item['value'], $candidate['value'])) {
					continue 2;
				}
			}
			$merged[] = $candidate;
		}

		return $merged;
	}

	/** @param array<string, mixed> $left @param array<string, mixed> $right */
	private function sameIdentity(array $left, array $right): bool
	{
		if (count($left) !== count($right)) {
			return false;
		}
		foreach ($left as $field => $leftValue) {
			if (! array_key_exists($field, $right) || ! $this->sameValue($leftValue, $right[$field])) {
				return false;
			}
		}

		return true;
	}

	private function sameValue(mixed $left, mixed $right): bool
	{
		return $left instanceof ValueRef && $right instanceof ValueRef ? $left->equals($right) : $left === $right;
	}
}
