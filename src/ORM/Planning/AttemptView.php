<?php

declare(strict_types=1);

namespace ON\Data\ORM\Planning;

use function array_combine;
use function array_key_exists;
use function array_replace;
use function array_slice;
use function array_values;
use Closure;
use function count;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\ReferenceSide;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Key;
use ON\Data\ORM\Execution\Outcome;
use function ON\Data\ORM\Support\collectionPrimaryKey;
use ON\Data\ORM\Write\ChangeOperation;
use function ON\Data\Record\extractKeyTuple;
use ON\Data\Record\Record;
use ON\Data\Record\RecordIndexInterface;
use ON\Data\Record\RecordStore;
use ON\Data\Record\ValueRef;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use RuntimeException;
use function spl_object_id;

/**
 * Read-only view of the current flush attempt, overlaying applied effects onto the confirmed RecordStore.
 *
 * Pending (unexecuted) commands never appear in applied lookups (`findUnique`, `findBy`, `follow`, `field`).
 * Use `confirmed()` when a caller explicitly needs pre-attempt store state, and `resolveValue()` when
 * matching or coalescing pending write values.
 */
final class AttemptView implements RecordIndexInterface
{
	private int $derivedCount = -1;
	private ?Outcome $derivedLast = null;

	/** @var array<int, array<string, mixed>> */
	private array $derivedWorking = [];

	/** @var array<int, array<string, mixed>> */
	private array $derivedObserved = [];

	/** @var array<int, 'alive'|'removed'> */
	private array $derivedStatus = [];

	/** @var array<int, true> */
	private array $derivedCreated = [];

	/** @var array<int, array<int, Record>> */
	private array $derivedAlive = [];

	/**
	 * @param Closure(): ?StagedRecordStateInterface $staged
	 * @param Closure(): list<Outcome> $outcomes
	 * @param Closure(): list<Command> $commands
	 */
	public function __construct(
		private readonly ?RecordStore $records,
		private readonly Closure $staged,
		private readonly Closure $outcomes,
		private readonly Closure $commands,
	) {
	}

	/** Explicit read-only access to the confirmed pre-attempt store. */
	public function confirmed(): ?RecordIndexInterface
	{
		return $this->records;
	}

	public function contains(Record $record): bool
	{
		if ($this->isRemoved($record) || $this->isEvicted($record)) {
			return false;
		}
		$staged = ($this->staged)();
		if ($staged !== null) {
			return $staged->stagedFields($record) !== null || ($this->records?->contains($record) ?? false);
		}
		$this->ensureDerived();

		return isset($this->derivedWorking[spl_object_id($record)]) || ($this->records?->contains($record) ?? false);
	}

	public function isDeleted(Record $record): bool
	{
		return $record->isDeleted() || $this->isRemoved($record);
	}

	public function isCreatedInAttempt(Record $record): bool
	{
		$staged = ($this->staged)();
		if ($staged !== null) {
			return $staged->isCreated($record);
		}
		$this->ensureDerived();

		return isset($this->derivedCreated[spl_object_id($record)]);
	}

	/** @return array<string, mixed> Effective fields for $record (empty if removed or evicted). */
	public function fields(Record $record): array
	{
		if ($this->isRemoved($record) || $this->isEvicted($record)) {
			return [];
		}

		return $this->stagedFields($record) ?? $record->fields();
	}

	public function field(Record $record, string $field, bool &$found = false): mixed
	{
		$found = false;
		if ($this->isRemoved($record) || $this->isEvicted($record)) {
			return null;
		}
		$staged = $this->stagedFields($record);
		if ($staged !== null) {
			if (array_key_exists($field, $staged)) {
				$found = true;

				return $staged[$field];
			}

			return null;
		}
		$found = $record->has($field);

		return $found ? $record->get($field) : null;
	}

	/**
	 * @param list<string> $fields
	 * @return list<int|string>|null
	 */
	public function scalarTuple(Record $record, array $fields): ?array
	{
		return extractKeyTuple($fields, $this->fields($record));
	}

	/** Reads only values written or observed by applied commands in this attempt. */
	public function provisionalField(Record $record, string $field, bool &$found = false): mixed
	{
		$found = false;
		$staged = ($this->staged)();
		if ($staged !== null) {
			return $staged->readObservedField($record, $field, $found);
		}
		$this->ensureDerived();
		$oid = spl_object_id($record);
		if (isset($this->derivedObserved[$oid]) && array_key_exists($field, $this->derivedObserved[$oid])) {
			$found = true;

			return $this->derivedObserved[$oid][$field];
		}

		return null;
	}

	/** Effective primary key for a live record, or null if unknown, removed, or evicted. */
	public function keyOf(Record $record): ?Key
	{
		if ($this->isRemoved($record) || $this->isEvicted($record)) {
			return null;
		}
		if ($record->hasKey()) {
			return $record->key();
		}

		return $this->extractPrimaryKey($record);
	}

	/** Confirmed key when present, otherwise a primary key produced during this attempt. */
	public function provisionalKey(Record $record): ?Key
	{
		if ($record->hasKey()) {
			return $record->key();
		}
		if ($this->isRemoved($record) || $this->isEvicted($record)) {
			return null;
		}

		return $this->extractPrimaryKey($record);
	}

	public function find(Key $key): ?Record
	{
		Record::assertSupportedKey($key);

		return $this->findMatchingUnique($key->getCollection(), $key->getValues());
	}

	/** @param array<string, mixed> $fieldMap */
	public function findMatchingUnique(CollectionInterface $collection, array $fieldMap): ?Record
	{
		$found = null;
		foreach ($collection->getUniqueKeys() as $key) {
			$tuple = extractKeyTuple($key, $fieldMap);
			if ($tuple === null) {
				continue;
			}
			$candidate = $this->findUnique($collection, $key, $tuple);
			if ($candidate !== null) {
				if ($found !== null && $found !== $candidate) {
					throw new RuntimeException("Ambiguous unique key match on '{$collection->getName()}'.");
				}
				$found = $candidate;
			}
		}

		return $found;
	}

	public function findUnique(CollectionInterface $collection, array $fields, array $values): ?Record
	{
		$encoded = RecordStore::encodeTuple($values);
		foreach ($this->stagedAliveRecords($collection) as $record) {
			$tuple = extractKeyTuple($fields, $this->fields($record));
			if ($tuple !== null && RecordStore::encodeTuple($tuple) === $encoded) {
				return $record;
			}
		}

		$candidate = $this->records?->findUnique($collection, $fields, $values);
		if ($candidate === null || $this->isRemoved($candidate) || $this->isEvicted($candidate)) {
			return null;
		}
		$staged = $this->stagedFields($candidate);
		if ($staged !== null) {
			$tuple = extractKeyTuple($fields, $staged);
			if ($tuple === null || RecordStore::encodeTuple($tuple) !== $encoded) {
				return null;
			}
		}

		return $candidate;
	}

	public function findBy(CollectionInterface $collection, array $fields, array $values): array
	{
		$encoded = RecordStore::encodeTuple($values);
		$matches = [];
		$seen = [];
		foreach ($this->records?->findBy($collection, $fields, $values) ?? [] as $record) {
			$oid = spl_object_id($record);
			if ($this->isRemoved($record) || $this->isEvicted($record)) {
				continue;
			}
			$staged = $this->stagedFields($record);
			if ($staged !== null) {
				$tuple = extractKeyTuple($fields, $staged);
				if ($tuple === null || RecordStore::encodeTuple($tuple) !== $encoded) {
					continue;
				}
			}
			$seen[$oid] = true;
			$matches[] = $record;
		}

		foreach ($this->stagedAliveRecords($collection) as $record) {
			$oid = spl_object_id($record);
			if (isset($seen[$oid])) {
				continue;
			}
			$tuple = extractKeyTuple($fields, $this->fields($record));
			if ($tuple !== null && RecordStore::encodeTuple($tuple) === $encoded) {
				$seen[$oid] = true;
				$matches[] = $record;
			}
		}

		return $matches;
	}

	public function coverage(CollectionInterface $collection, array $fields, array $values): RelationCoverage
	{
		$staged = ($this->staged)();
		if ($staged !== null && ($staged->isCollectionInvalidated($collection) || $staged->isSliceInvalidated($collection, $fields, $values))) {
			return $this->findBy($collection, $fields, $values) !== []
				? RelationCoverage::Partial
				: RelationCoverage::Unknown;
		}

		$confirmed = $this->records?->coverage($collection, $fields, $values) ?? RelationCoverage::Unknown;
		if ($confirmed === RelationCoverage::Full) {
			return RelationCoverage::Full;
		}
		if ($this->findBy($collection, $fields, $values) !== []) {
			return RelationCoverage::Partial;
		}

		return $confirmed;
	}

	public function follow(Record $source, RelationSchema $link): array
	{
		if ($source->collection !== $link->source) {
			throw new LogicException('Cannot follow a link from another collection.');
		}
		if ($this->isRemoved($source) || $this->isEvicted($source)) {
			return ['members' => [], 'coverage' => RelationCoverage::Unknown];
		}

		$left = $link->keys->getLeftFields();
		$right = $link->keys->getRightFields();
		$tuple = $this->scalarTuple($source, $left);
		if ($tuple === null) {
			$knownNull = false;
			foreach ($left as $field) {
				$found = false;
				$value = $this->field($source, $field, $found);
				if (! $found) {
					return ['members' => [], 'coverage' => RelationCoverage::Unknown];
				}
				$knownNull = $knownNull || $value === null;
			}

			return ['members' => [], 'coverage' => $knownNull && $link->referenceSide === ReferenceSide::SOURCE
				? RelationCoverage::Full
				: RelationCoverage::Unknown];
		}

		if ($link->referenceSide === ReferenceSide::SOURCE && $link->cardinality->isSingle()) {
			$values = null;
			foreach ($link->target->getUniqueKeys() as $key) {
				if (count($key) !== count($right)) {
					continue;
				}
				$ordered = $tuple;
				if ($right !== $key) {
					$values ??= array_combine($right, $tuple);
					$ordered = extractKeyTuple($key, $values);
					if ($ordered === null) {
						continue;
					}
				}
				$target = $this->findUnique($link->target, $key, $ordered);

				return $target === null
					? ['members' => [], 'coverage' => RelationCoverage::Partial]
					: ['members' => [$target], 'coverage' => RelationCoverage::Full];
			}
		}

		$members = $this->findBy($link->target, $right, $tuple);
		if ($link->cardinality->isSingle() && count($members) > 1) {
			throw new RuntimeException("Singular link from '{$link->source->getName()}' to '{$link->target->getName()}' has more than one target.");
		}

		$staged = ($this->staged)();
		$invalidated = $staged !== null
			&& ($staged->isCollectionInvalidated($link->target) || $staged->isSliceInvalidated($link->target, $right, $tuple));
		if ($this->isCreatedInAttempt($source) && ! $invalidated) {
			return ['members' => $members, 'coverage' => RelationCoverage::Full];
		}

		return ['members' => $members, 'coverage' => $this->coverage($link->target, $right, $tuple)];
	}

	public function followPath(Record $owner, array $links): array
	{
		if ($links === []) {
			return ['members' => [], 'coverage' => RelationCoverage::Unknown];
		}

		$result = $this->follow($owner, $links[0]);
		foreach (array_slice($links, 1) as $link) {
			$members = [];
			foreach ($result['members'] as $source) {
				$next = $this->follow($source, $link);
				if ($next['coverage'] !== RelationCoverage::Full) {
					$result['coverage'] = RelationCoverage::Partial;
				}
				foreach ($next['members'] as $member) {
					$members[spl_object_id($member)] = $member;
				}
			}
			$result['members'] = array_values($members);
		}

		return $result;
	}

	/** Resolve a ValueRef strictly from applied or confirmed state. */
	public function resolveAppliedValue(mixed $value, bool &$resolved = false): mixed
	{
		if (! $value instanceof ValueRef) {
			$resolved = true;

			return $value;
		}

		$resolved = false;
		$result = $this->field($value->record, $value->fieldName(), $resolved);

		return $resolved ? $result : $value;
	}

	public function readReference(ValueRef $reference): mixed
	{
		$found = false;
		$resolved = $this->resolveAppliedValue($reference, $found);
		if ($found) {
			return $resolved;
		}

		throw new RuntimeException("Unresolved ValueRef '{$reference->record->collection->getName()}.{$reference->fieldName()}'.");
	}

	/** Resolve a value through applied state and optionally pending commands, keeping generated-key placeholders tied to their owning record. */
	public function resolveValue(mixed $value, bool $includePending = true): mixed
	{
		return $this->resolveValueInternal($value, $includePending, []);
	}

	/** @param array<string, true> $visiting */
	private function resolveValueInternal(mixed $value, bool $includePending, array $visiting): mixed
	{
		if (! $value instanceof ValueRef) {
			return $value;
		}
		$record = $value->record;
		$field = $value->fieldName();
		$key = spl_object_id($record) . ':' . $field;
		if (isset($visiting[$key])) {
			return $value;
		}
		$visiting[$key] = true;

		$commands = $includePending ? ($this->commands)() : [];
		if ($includePending) {
			for ($i = count($commands) - 1; $i >= 0; $i--) {
				$cmd = $commands[$i];
				if ($cmd->isFrozen() || $cmd->record() !== $record || ($cmd->kind !== ChangeOperation::Create && $cmd->kind !== ChangeOperation::Update)) {
					continue;
				}
				if (! $cmd->values->has($field)) {
					continue;
				}
				$candidate = $cmd->values->get($field);
				// NULL on a CREATE is a placeholder for a generated key; preserve record identity until execution.
				if ($cmd->kind === ChangeOperation::Create && $candidate === null) {
					return $value;
				}

				return $candidate instanceof ValueRef
					? $this->resolveValueInternal($candidate, true, $visiting)
					: $candidate;
			}
		}

		$staged = $this->stagedFields($record);
		if ($staged !== null && array_key_exists($field, $staged)) {
			return $staged[$field];
		}
		if ($this->isRemoved($record) || $this->isEvicted($record)) {
			return $value;
		}

		if ($includePending) {
			for ($i = count($commands) - 1; $i >= 0; $i--) {
				$cmd = $commands[$i];
				if (! $cmd->isFrozen() || $cmd->kind !== ChangeOperation::Create || $cmd->record() !== $record || ! $cmd->values->has($field)) {
					continue;
				}
				$candidate = $cmd->values->get($field);
				if ($candidate === null) {
					return $value;
				}

				return $candidate instanceof ValueRef
					? $this->resolveValueInternal($candidate, true, $visiting)
					: $candidate;
			}
		}

		return $record->has($field) ? $record->get($field) : $value;
	}

	private function extractPrimaryKey(Record $record): ?Key
	{
		$pkCols = collectionPrimaryKey($record->collection);
		if ($pkCols === []) {
			return null;
		}
		$tuple = extractKeyTuple($pkCols, $this->fields($record));
		if ($tuple === null) {
			return null;
		}

		return $record->collection->getKeyFromRecord(array_combine($pkCols, $tuple));
	}

	/** @return array<string, mixed>|null */
	private function stagedFields(Record $record): ?array
	{
		$staged = ($this->staged)();
		if ($staged !== null) {
			return $staged->stagedFields($record);
		}
		$this->ensureDerived();

		return $this->derivedWorking[spl_object_id($record)] ?? null;
	}

	private function isRemoved(Record $record): bool
	{
		$staged = ($this->staged)();
		if ($staged !== null) {
			return $staged->isRemoved($record);
		}
		$this->ensureDerived();

		return ($this->derivedStatus[spl_object_id($record)] ?? null) === 'removed';
	}

	private function isEvicted(Record $record): bool
	{
		$staged = ($this->staged)();
		if ($staged !== null) {
			return $staged->isEvicted($record);
		}

		return false;
	}

	/** @return list<Record> */
	private function stagedAliveRecords(CollectionInterface $collection): array
	{
		$staged = ($this->staged)();
		if ($staged !== null) {
			return $staged->stagedAliveRecords($collection);
		}
		$this->ensureDerived();

		return array_values($this->derivedAlive[spl_object_id($collection)] ?? []);
	}

	private function ensureDerived(): void
	{
		$outcomes = ($this->outcomes)();
		$count = count($outcomes);
		$last = $count > 0 ? $outcomes[$count - 1] : null;
		if ($count === $this->derivedCount && $last === $this->derivedLast) {
			return;
		}

		$this->derivedCount = $count;
		$this->derivedLast = $last;
		$this->derivedWorking = [];
		$this->derivedObserved = [];
		$this->derivedStatus = [];
		$this->derivedCreated = [];
		$this->derivedAlive = [];

		foreach ($outcomes as $outcome) {
			if (! $outcome->applied()) {
				continue;
			}
			$cmd = $outcome->command;
			$record = $cmd->record();
			if ($record === null) {
				continue;
			}
			$oid = spl_object_id($record);
			$colId = spl_object_id($record->collection);
			if ($cmd->kind === ChangeOperation::Delete || $cmd->logicalOperation === ChangeOperation::Delete) {
				$this->derivedStatus[$oid] = 'removed';
				unset($this->derivedWorking[$oid], $this->derivedObserved[$oid], $this->derivedAlive[$colId][$oid], $this->derivedCreated[$oid]);

				continue;
			}

			$written = [];
			$cleared = [];
			foreach ($cmd->values->all() as $field => $val) {
				if ($val instanceof ValueRef) {
					$cleared[$field] = true;

					continue;
				}
				$written[$field] = $val;
			}
			$row = $outcome->firstRow();
			if ($row !== null) {
				foreach ($row as $field => $val) {
					unset($cleared[$field]);
					$written[$field] = $val;
				}
			}
			if ($outcome->generatedKey !== null) {
				foreach ($outcome->generatedKey->getValues() as $field => $val) {
					unset($cleared[$field]);
					$written[$field] = $val;
				}
			}

			$nextWorking = array_replace($this->derivedWorking[$oid] ?? $record->fields(), $written);
			$nextObserved = array_replace($this->derivedObserved[$oid] ?? [], $written);
			foreach ($cleared as $field => $_) {
				unset($nextWorking[$field], $nextObserved[$field]);
			}
			$this->derivedWorking[$oid] = $nextWorking;
			$this->derivedObserved[$oid] = $nextObserved;
			$this->derivedStatus[$oid] = 'alive';
			$this->derivedAlive[$colId][$oid] = $record;
			if ($cmd->kind === ChangeOperation::Create && ! ($this->records?->contains($record) ?? false)) {
				$this->derivedCreated[$oid] = true;
			}
		}
	}
}
