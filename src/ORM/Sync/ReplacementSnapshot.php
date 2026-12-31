<?php

declare(strict_types=1);

namespace ON\Data\ORM\Sync;

use ON\Data\Mapper\PropertySnapshot;
use ON\Data\ORM\Representation\RepresentationTracker;
use ON\Data\ORM\Write\EntityRef;
use ON\Data\ORM\Write\WriteIntent;
use ON\Data\Record\Record;
use ON\Data\Schema\RepresentationSchema;
use RuntimeException;
use WeakMap;

/** Membership visible when a to-many replacement was requested. No discovery or I/O. */
final class ReplacementSnapshot
{
	/** @var WeakMap<object, array<string, list<object>>> */
	private WeakMap $members;

	public function __construct(
		RepresentationTracker $tracker,
		Record $owner,
		string $relation,
		PropertySnapshot $reader,
		iterable $pending,
	) {
		$this->members = new WeakMap();
		foreach ($tracker->getProjections($owner) as $dto => $tracked) {
			$this->capture($reader, $dto, $relation, $tracked->getSchema(), $tracked->getRelationBaselines());
		}
		foreach ($pending as $intent => $_) {
			$object = $intent->getTargetObject();
			if ($intent->isPending() && $object !== null && ! isset($this->members[$object])) {
				$this->capture($reader, $object, $relation, $intent->getTargetSchema(), []);
			}
		}
	}

	private function capture(PropertySnapshot $reader, object $dto, string $relation, ?RepresentationSchema $schema, array $baselines): void
	{
		$paths = [];
		foreach ($baselines as $path => $baseline) {
			if (($baseline['relationName'] ?? $path) === $relation) {
				$paths[] = $path;
			}
		}
		if ($paths === []) {
			foreach ($schema?->getRelations() ?? [] as $entry) {
				if ($entry->getRelationName() === $relation) {
					$paths[] = $entry->getPath();
				}
			}
		}
		if ($paths === [] && $schema?->hasPath($relation)) {
			return;
		}
		$props = $reader->read($dto);
		foreach ($paths ?: [$relation] as $path) {
			$items = $props[$path] ?? [];
			if (is_array($items)) {
				$this->members[$dto] ??= [];
				$this->members[$dto][$path] = array_values($items);
			}
		}
	}

	/** @return list<object>|null */
	public function membersAt(object $dto, string $path): ?array
	{
		return $this->members[$dto][$path] ?? null;
	}

	/** @return array{list<object>, array<array-key, Record>} Added objects and removed records by identity. */
	public function changes(object $dto, string $path, array $items, RepresentationTracker $tracker, array $baseline, array $intents): array
	{
		$before = self::index($this->membersAt($dto, $path) ?? $baseline, $tracker, $intents);
		$after = self::index($items, $tracker, $intents);
		$removed = [];
		foreach (array_diff_key($before, $after) as $id => $item) {
			$record = self::memberIdentity($item, $tracker, $intents);
			if ($record instanceof Record) {
				$removed[$id] = $record;
			}
		}

		return [array_values(array_diff_key($after, $before)), $removed];
	}

	/** @internal Resolve a relation member without discovering or admitting a draft. */
	public static function memberIdentity(object $item, RepresentationTracker $tracker, array $intents): object
	{
		if ($item instanceof EntityRef) {
			return $item->getInternalRecord();
		}
		$intent = $item instanceof WriteIntent ? $item : ($intents[spl_object_id($item)] ?? null);

		return $intent?->hasRecord() ? $intent->getInternalRecord() : ($tracker->getRecord($item) ?? $item);
	}

	/** @return array<array-key, object> */
	private static function index(array $items, RepresentationTracker $tracker, array $intents): array
	{
		$members = [];
		foreach ($items as $item) {
			if (! is_object($item)) {
				throw new RuntimeException('Relation members must be objects.');
			}
			$identity = self::memberIdentity($item, $tracker, $intents);
			$members[$identity instanceof Record ? $identity->getIdentity() : spl_object_id($identity)] = $item;
		}

		return $members;
	}
}
