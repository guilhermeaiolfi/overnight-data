<?php

declare(strict_types=1);

namespace ON\Data\Record;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use RuntimeException;
use WeakMap;

/** Which logical fields this execution has observed. All values live on the records. */
final class RecordRead
{
	/** @var WeakMap<Record, array<string, true>> */
	private WeakMap $observed;

	/** Reuse the common mask for consecutive rows with the same projection. */
	private array $lastNames = [];
	private array $lastMask = [];

	public function __construct(
		public readonly RecordStore $store = new RecordStore(),
		private readonly ?Registry $registry = null,
	) {
		$store->assertCanPublishRead();
		$this->observed = new WeakMap();
	}

	public function add(CollectionInterface $collection, array $fields): Record
	{
		$this->checkRegistry($collection);
		foreach ($fields as $field => $_) {
			self::requireField($collection, $field);
		}

		if (! $collection->hasPrimaryKey() && $collection->getUniqueKeys() === []) {
			// Keyless positions have no session identity and expire with the execution.
			$record = new Record($collection, initialFields: $fields);
			$this->check($record, $record->fields());

			return $record;
		}

		return $this->store->observe($this, $collection, $fields);
	}

	/** @internal Called before installation, after alias expansion and identity resolution. */
	public function check(Record $record, array $fields): void
	{
		if (! isset($this->observed[$record])) {
			$names = array_keys($fields);
			if ($names !== $this->lastNames) {
				$this->lastNames = $names;
				$this->lastMask = array_fill_keys($names, true);
			}
			$this->observed[$record] = $this->lastMask;

			return;
		}
		$seen = $this->observed[$record];
		foreach ($fields as $field => $value) {
			if (isset($seen[$field])) {
				$previous = $record->get($field);
				if ($previous !== $value && ! (is_object($value) && is_object($previous) && $previous == $value)) {
					throw new RuntimeException("Fetched values disagree on field '{$field}' of '{$record->collection->getName()}'.");
				}
			} else {
				$seen[$field] = true;
			}
		}
		$this->observed[$record] = $seen;
	}

	public function has(Record $record, string $field): bool
	{
		return isset($this->observed[$record][$field]);
	}

	public function read(Record $record, string $field, mixed &$value): bool
	{
		if (! isset($this->observed[$record][$field]) || ! $record->has($field)) {
			return false;
		}
		$value = $record->get($field);

		return true;
	}

	public function fields(Record $record): array
	{
		$fields = $record->fields();
		$observed = $this->observed[$record] ?? [];

		return array_intersect_key($fields, $observed);
	}

	public function observe(array $observation): void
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
		$this->store->reconcileRead($collection, $members, $observation['slices']);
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
}
