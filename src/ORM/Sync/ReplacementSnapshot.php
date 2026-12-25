<?php

declare(strict_types=1);

namespace ON\Data\ORM\Sync;

use ON\Data\ORM\Representation\ProjectionTracker;
use ON\Data\ORM\Representation\Sync\RepresentationReader;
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
		ProjectionTracker $tracker,
		Record $owner,
		string $relation,
		RepresentationReader $reader,
		iterable $pending,
	) {
		$this->members = new WeakMap();
		foreach ($tracker->projectionsOf($owner) as $dto => $tracked) {
			$this->capture($reader, $dto, $relation, $tracked->schema, $tracked->relationBaselines);
		}
		foreach ($pending as $intent => $_) {
			$object = $intent->targetObject();
			if ($intent->isPending() && $object !== null && ! isset($this->members[$object])) {
				$this->capture($reader, $object, $relation, $intent->targetSchema(), []);
			}
		}
	}

	private function capture(RepresentationReader $reader, object $dto, string $relation, ?RepresentationSchema $schema, array $baselines): void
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
		if ($paths === [] && ($schema?->hasField($relation) || $schema?->hasExpression($relation))) {
			return;
		}
		$props = $reader->propertiesOf($dto);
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

	/** @return array{list<object>, list<Record>} Added objects and removed records. */
	public function changes(object $dto, string $path, array $items, ProjectionTracker $tracker, array $baseline, array $intents): array
	{
		$before = self::index($this->membersAt($dto, $path) ?? $baseline, $tracker, $intents);
		$after = self::index($items, $tracker, $intents);
		$removed = [];
		foreach (array_diff_key($before, $after) as $item) {
			$record = self::identity($item, $tracker, $intents);
			if ($record instanceof Record) {
				$removed[] = $record;
			}
		}

		return [array_values(array_diff_key($after, $before)), $removed];
	}

	/** @return array<int, object> */
	private static function index(array $items, ProjectionTracker $tracker, array $intents): array
	{
		$members = [];
		foreach ($items as $item) {
			if (! is_object($item)) {
				throw new RuntimeException('Relation members must be objects.');
			}
			$members[spl_object_id(self::identity($item, $tracker, $intents))] = $item;
		}

		return $members;
	}

	private static function identity(object $item, ProjectionTracker $tracker, array $intents): object
	{
		if ($item instanceof EntityRef) {
			return $item->internalRecord();
		}
		$intent = $item instanceof WriteIntent ? $item : ($intents[spl_object_id($item)] ?? null);

		return $intent?->hasRecord() ? $intent->internalRecord() : ($tracker->recordOf($item) ?? $item);
	}
}
