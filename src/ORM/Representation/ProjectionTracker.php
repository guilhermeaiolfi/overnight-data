<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation;

use function array_key_exists;
use function array_values;
use Closure;
use function is_object;
use ON\Data\ORM\Sync\SyncObservation;
use ON\Data\ORM\Write\EntityRef;
use ON\Data\ORM\Write\WriteIntent;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Data\Schema\RepresentationSchema;
use function spl_object_id;
use WeakMap;

/**
 * Tracks writable projections for one session by DTO identity without keeping DTOs alive.
 *
 * Hydration registers projections atomically through the active RecordStore savepoint.
 * Sync and reconciliation use the same participation rules over the tracked DTOs.
 */
final class ProjectionTracker
{
	/** @var WeakMap<object, TrackedRepresentation> */
	private WeakMap $representations;

	/** @var WeakMap<Record, WeakMap<object, true>>|null Built on the first replacement. */
	private ?WeakMap $byOwner = null;

	private ?string $savepointKey = null;

	private ?Closure $createSavepoint = null;

	private ?Closure $absorbSavepoint = null;

	private ?Closure $rollbackSavepoint = null;

	public function __construct(
		private readonly ?RecordStore $store = null,
	) {
		$this->representations = new WeakMap();
	}

	/**
	 * @param array<int|string, Record> $sources
	 * @param array<array-key, mixed> $properties Mapped values to compare with subsequent edits.
	 * @param array<string, array{int|string, string}>|null $fieldBindings Paths available through this context.
	 */
	public function attach(
		object $dto,
		RepresentationSchema $schema,
		array $sources,
		array $properties,
		?array $fieldBindings = null,
		array $computed = [],
	): TrackedRepresentation {
		$tracked = new TrackedRepresentation($schema, $sources, $properties);
		$this->rememberAttachment($dto);
		$previous = $this->representations[$dto] ?? null;
		if ($previous !== null && $previous->rootRecord() !== $tracked->rootRecord()) {
			$this->store?->bind($previous->rootRecord(), $dto, null);
		}
		$this->installAttachment($dto, $tracked);
		$this->store?->bind($tracked->rootRecord(), $dto, [
			'fields' => $fieldBindings ?? $tracked->schema->fieldBindings(),
			'sources' => $tracked->recordsBySourceKey,
			'values' => $computed,
			'relations' => $tracked->relationBaselines,
		]);

		return $tracked;
	}

	/** @internal Preserve the original field selection when membership changes. */
	public function refreshRelations(object $dto, TrackedRepresentation $tracked): void
	{
		$record = $tracked->rootRecord();
		$entry = $record->context($dto);
		if ($entry !== null && $entry['relations'] !== $tracked->relationBaselines) {
			$entry['relations'] = $tracked->relationBaselines;
			$this->store?->bind($record, $dto, $entry);
		}
	}

	/**
	 * @internal Extend one DTO's schema on commit without mutating the shared schema used by other DTOs.
	 * @param list<FieldNode> $fields
	 */
	public function extendSchema(TrackedRepresentation $tracked, array $fields): void
	{
		if ($fields === []) {
			return;
		}
		$tracked->schema = $tracked->schema->withAdditionalFields(...$fields);
		foreach ($fields as $field) {
			unset($tracked->unselectedBaseline[$field->getPath()]);
		}
	}

	/**
	 * @internal Expose newly confirmed scalar paths through this DTO's contextual read.
	 * @param array<string, array{int|string, string}> $fields
	 */
	public function refreshFields(object $dto, TrackedRepresentation $tracked, array $fields): void
	{
		if ($fields === []) {
			return;
		}
		$record = $tracked->rootRecord();
		$entry = $record->context($dto);
		if ($entry === null) {
			return;
		}
		$updated = $entry['fields'] + $fields;
		if ($updated !== $entry['fields']) {
			$entry['fields'] = $updated;
			$this->store?->bind($record, $dto, $entry);
		}
	}

	/** @return iterable<object, TrackedRepresentation> */
	public function projectionsOf(Record $owner): iterable
	{
		if ($this->byOwner === null) {
			$this->byOwner = new WeakMap();
			foreach ($this->representations as $dto => $tracked) {
				$this->byOwner[$tracked->rootRecord()] ??= new WeakMap();
				$this->byOwner[$tracked->rootRecord()][$dto] = true;
			}
		}

		foreach ($this->byOwner[$owner] ?? [] as $dto => $_) {
			$tracked = $this->representations[$dto];
			if (! $tracked->ignored) {
				yield $dto => $tracked;
			}
		}
	}

	/**
	 * Record the mapped baseline and the corresponding contextual selection.
	 *
	 * @param list<Record> $members
	 * @param class-string|null $memberClass
	 * @param array<array-key, mixed> $mappedItems Original mapped objects for keyed collection entries.
	 */
	public function trackRelation(
		object $dto,
		string $relation,
		RelationCoverage $coverage,
		array $members,
		bool $singular = false,
		bool $filtered = false,
		?string $orderSpec = null,
		?string $relationName = null,
		bool $storesRecords = false,
		?string $memberClass = null,
		array $mappedItems = [],
	): void {
		$tracked = $this->representations[$dto];
		$this->rememberRelationBaseline($tracked, $relation);
		$entry = [
			'coverage' => $coverage,
			'members' => array_values($members),
			'singular' => $singular,
			'filtered' => $filtered,
			'orderSpec' => $orderSpec,
		];
		if ($relationName !== null && $relationName !== $relation) {
			$entry['relationName'] = $relationName;
		}
		if ($storesRecords) {
			$entry['storesRecords'] = true;
		}
		if ($memberClass !== null) {
			$entry['memberClass'] = $memberClass;
		}
		if (! $singular && $tracked->schema->hasRelation($relation)
			&& $tracked->schema->getRelation($relation)->getOccurrenceSource() !== null) {
			$entry['occurrences'] = $this->occurrencesOf($mappedItems);
		}
		$tracked->relationBaselines[$relation] = $entry;
		$this->refreshRelations($dto, $tracked);
	}

	/** Exclui a representação de sync/reconciliação automática, preservando a identidade conhecida do Record. */
	public function ignore(object $dto): void
	{
		if (isset($this->representations[$dto])) {
			$tracked = $this->representations[$dto];
			if (! $tracked->ignored) {
				$this->rememberIgnored($tracked);
				$tracked->ignored = true;
			}
		}
	}

	private function installAttachment(object $dto, ?TrackedRepresentation $tracked): void
	{
		if ($this->byOwner !== null) {
			if (isset($this->representations[$dto])) {
				unset($this->byOwner[$this->representations[$dto]->rootRecord()][$dto]);
			}
			if ($tracked !== null) {
				$this->byOwner[$tracked->rootRecord()] ??= new WeakMap();
				$this->byOwner[$tracked->rootRecord()][$dto] = true;
			}
		}
		if ($tracked === null) {
			unset($this->representations[$dto]);
		} else {
			$this->representations[$dto] = $tracked;
		}
	}

	private function rememberAttachment(object $dto): void
	{
		$state = $this->activeSavepoint();
		if ($state === null || isset($state->attachments[$dto])) {
			return;
		}
		$state->attachments[$dto] = $this->representations[$dto] ?? false;
	}

	private function rememberRelationBaseline(TrackedRepresentation $tracked, string $relation): void
	{
		$state = $this->activeSavepoint();
		if ($state === null) {
			return;
		}
		$state->relationBaselines ??= new WeakMap();
		$recorded = $state->relationBaselines[$tracked] ?? [];
		if (array_key_exists($relation, $recorded)) {
			return;
		}
		$recorded[$relation] = array_key_exists($relation, $tracked->relationBaselines)
			? $tracked->relationBaselines[$relation]
			: false;
		$state->relationBaselines[$tracked] = $recorded;
	}

	private function rememberIgnored(TrackedRepresentation $tracked): void
	{
		$state = $this->activeSavepoint();
		if ($state === null) {
			return;
		}
		$state->ignored ??= new WeakMap();
		if (isset($state->ignored[$tracked])) {
			return;
		}
		$state->ignored[$tracked] = $tracked->ignored;
	}

	private function activeSavepoint(): ?object
	{
		if ($this->store === null || ! $this->store->inAtomic()) {
			return null;
		}
		$this->savepointKey ??= 'projection:' . spl_object_id($this);
		$this->createSavepoint ??= static fn (): object => new class () {
			/** @var WeakMap<object, TrackedRepresentation|false> */
			public WeakMap $attachments;

			/** @var WeakMap<TrackedRepresentation, array<string, mixed>>|null */
			public ?WeakMap $relationBaselines = null;

			/** @var WeakMap<TrackedRepresentation, bool>|null */
			public ?WeakMap $ignored = null;

			public function __construct()
			{
				$this->attachments = new WeakMap();
			}
		};
		$this->absorbSavepoint ??= static function (object $parent, object $child): void {
			foreach ($child->attachments as $dto => $previous) {
				if (! isset($parent->attachments[$dto])) {
					$parent->attachments[$dto] = $previous;
				}
			}
			if ($child->relationBaselines !== null) {
				$parent->relationBaselines ??= new WeakMap();
				foreach ($child->relationBaselines as $tracked => $baselines) {
					$existing = $parent->relationBaselines[$tracked] ?? [];
					$parent->relationBaselines[$tracked] = $existing + $baselines;
				}
			}
			if ($child->ignored !== null) {
				$parent->ignored ??= new WeakMap();
				foreach ($child->ignored as $tracked => $previous) {
					if (! isset($parent->ignored[$tracked])) {
						$parent->ignored[$tracked] = $previous;
					}
				}
			}
		};
		$this->rollbackSavepoint ??= function (object $state): void {
			if ($state->relationBaselines !== null) {
				foreach ($state->relationBaselines as $tracked => $baselines) {
					foreach ($baselines as $relation => $previous) {
						if ($previous === false) {
							unset($tracked->relationBaselines[$relation]);
						} else {
							$tracked->relationBaselines[$relation] = $previous;
						}
					}
				}
			}
			if ($state->ignored !== null) {
				foreach ($state->ignored as $tracked => $previous) {
					$tracked->ignored = $previous;
				}
			}
			foreach ($state->attachments as $dto => $previous) {
				$this->installAttachment($dto, $previous === false ? null : $previous);
			}
		};

		return $this->store->savepoint(
			$this->savepointKey,
			$this->createSavepoint,
			$this->absorbSavepoint,
			$this->rollbackSavepoint,
		);
	}

	/** @return array<int, array{Record, Record}> Occurrence and destination by occurrence identity. */
	public function occurrencesOf(array $items): array
	{
		$occurrences = [];
		foreach ($items as $item) {
			$tracked = is_object($item) ? $this->trackedOf($item) : null;
			if ($tracked?->occurrence !== null) {
				$occurrences[spl_object_id($tracked->occurrence)] = [$tracked->occurrence, $tracked->rootRecord()];
			}
		}

		return $occurrences;
	}

	public function recordOf(object $dto): ?Record
	{
		return isset($this->representations[$dto]) ? $this->representations[$dto]->rootRecord() : null;
	}

	/** @internal Resolve a relation member without discovering or admitting a draft. */
	public function memberIdentity(object $item, array $intents): object
	{
		if ($item instanceof EntityRef) {
			return $item->internalRecord();
		}
		$intent = $item instanceof WriteIntent ? $item : ($intents[spl_object_id($item)] ?? null);

		return $intent?->hasRecord() ? $intent->internalRecord() : ($this->recordOf($item) ?? $item);
	}

	public function trackedOf(object $dto): ?TrackedRepresentation
	{
		return $this->representations[$dto] ?? null;
	}

	/**
	 * Critério único de participação por fase, iterando a WeakMap uma única vez (zero listas intermediárias, zero seen):
	 * - elegível (!ignored): participa de escalares e relações (includeRelations: true);
	 * - ignorado presente em $evidence: participa apenas de escalares nesta tentativa (includeRelations: false).
	 *
	 * @return iterable<object, array{tracked: TrackedRepresentation, includeRelations: bool}>
	 */
	public function participating(?SyncObservation $evidence = null): iterable
	{
		foreach ($this->representations as $dto => $tracked) {
			if (! $tracked->ignored) {
				yield $dto => ['tracked' => $tracked, 'includeRelations' => true];

				continue;
			}
			if ($evidence?->isExplicitUpdate($dto)) {
				yield $dto => ['tracked' => $tracked, 'includeRelations' => false];
			}
		}
	}
}
