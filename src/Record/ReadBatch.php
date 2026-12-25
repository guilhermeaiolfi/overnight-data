<?php

declare(strict_types=1);

namespace ON\Data\Record;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use RuntimeException;

/**
 * One fetch's logical values in first-seen order. Slots are local to this
 * batch, never persistent identities. A row without a key gets its own slot.
 *
 * @internal
 */
final class ReadBatch
{
	/** @var array<int, array<int, array<string, int>>> Collection, declared key, tuple => slot. */
	private array $slots = [];

	/** @var list<array{CollectionInterface, array<string, mixed>}> */
	private array $rows = [];

	/** @var list<array{CollectionInterface, list<int>, array}> */
	private array $coverage = [];

	public function __construct(private readonly RecordStore $store = new RecordStore(), private readonly ?Registry $registry = null)
	{
	}

	/** @return list<int> Member slots in loader order. */
	public function observe(array $observation): array
	{
		$collection = $observation['collection'];
		$this->checkRegistry($collection);
		foreach ($observation['slices'] as $slice) {
			foreach ($slice['fields'] as $field) {
				self::requireField($collection, $field);
			}
		}
		$members = [];
		foreach ($observation['rows'] as $row) {
			$members[] = $this->add($collection, $row);
		}
		if ($observation['slices'] !== []) {
			$this->coverage[] = [$collection, $members, $observation['slices']];
		}

		return $members;
	}

	/** @param array<string, mixed> $fields */
	public function add(CollectionInterface $collection, array $fields): int
	{
		$this->checkRegistry($collection);
		foreach ($fields as $field => $_) {
			self::requireField($collection, $field);
		}
		$fields = expandFieldAliases($collection, $fields);
		$id = spl_object_id($collection);
		$keys = $this->keys($collection, $fields);
		$slot = null;
		foreach ($keys as $index => $encoded) {
			$match = $this->slots[$id][$index][$encoded] ?? null;
			if ($match !== null) {
				if ($slot !== null && $match !== $slot) {
					throw new RuntimeException("Ambiguous unique key match on '{$collection->getName()}'.");
				}
				$slot = $match;
			}
		}

		if ($slot === null) {
			$slot = count($this->rows);
			$this->rows[] = [$collection, $fields];
		} else {
			$known = &$this->rows[$slot][1];
			foreach ($fields as $field => $value) {
				if (! array_key_exists($field, $known)) {
					$known[$field] = $value;
				} elseif ($known[$field] !== $value && ! (is_object($value) && is_object($known[$field]) && $known[$field] == $value)) {
					throw new RuntimeException("Fetched values disagree on field '{$field}' of '{$collection->getName()}'.");
				}
			}
			// Partial selections can complete another unique key together.
			if (count($collection->getUniqueKeys()) > 1) {
				$keys = $this->keys($collection, $known);
			}
		}
		foreach ($keys as $index => $encoded) {
			if (($this->slots[$id][$index][$encoded] ?? $slot) !== $slot) {
				throw new RuntimeException("Ambiguous unique key match on '{$collection->getName()}'.");
			}
			$this->slots[$id][$index][$encoded] = $slot;
		}

		return $slot;
	}

	/**
	 * A projection and a loader can identify a managed record by different keys.
	 * Use its keys only for matching. Never import its old values into this read.
	 *
	 * @param array<string, mixed> $fields
	 * @return array<int, string>
	 */
	private function keys(CollectionInterface $collection, array $fields): array
	{
		$unique = $collection->getUniqueKeys();
		$existing = count($unique) > 1 ? $this->store->findMatchingUnique($collection, $fields) : null;
		$keys = [];
		foreach ($unique as $index => $key) {
			$tuple = extractKeyTuple($key, $fields) ?? $existing?->scalarTuple($key);
			if ($tuple !== null) {
				$keys[$index] = RecordStore::encodeTuple($tuple);
			}
		}

		return $keys;
	}

	private function checkRegistry(CollectionInterface $collection): void
	{
		if ($this->registry !== null && $collection->getRegistry() !== $this->registry) {
			throw new InvalidArgumentException("Collection '{$collection->getName()}' belongs to a different Registry than this read.");
		}
	}

	private static function requireField(CollectionInterface $collection, string $field): void
	{
		if (! $collection->hasField($field)) {
			throw new InvalidArgumentException("Unknown logical field '{$field}' on '{$collection->getName()}'.");
		}
	}

	/** @return array<string, mixed> */
	public function fields(int $slot): array
	{
		return $this->rows[$slot][1];
	}

	public function collection(int $slot): CollectionInterface
	{
		return $this->rows[$slot][0];
	}

	/** @return list<Record> */
	public function publish(): array
	{
		return $this->store->publishRead($this->rows, $this->coverage);
	}
}
