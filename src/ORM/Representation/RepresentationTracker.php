<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation;

use function array_values;
use InvalidArgumentException;
use function is_object;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\ORM\Sync\SyncObservationInterface;
use ON\Data\Query\Result\ResultContext;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Data\Schema\RepresentationSchema;
use function spl_object_id;
use WeakMap;

/**
 * Tracks writable projections for one session by DTO identity without keeping DTOs alive.
 *
 * Attachment registers projections atomically through the active RecordStore savepoint.
 * Sync and reconciliation use the same participation rules over the tracked DTOs.
 */
final class RepresentationTracker
{
	/** @var WeakMap<object, TrackedRepresentation> */
	private WeakMap $representations;

	/** @var WeakMap<object, Record> */
	private WeakMap $reserved;

	/** @var WeakMap<Record, WeakMap<object, true>>|null Built on the first owner lookup. */
	private ?WeakMap $byOwner = null;

	public function __construct(
		private readonly ?RecordStore $store = null,
	) {
		$this->representations = new WeakMap();
		$this->reserved = new WeakMap();
	}

	/** @internal */
	public function trackedOrReservedRoot(object $dto): ?Record
	{
		return $this->recordOf($dto) ?? ($this->reserved[$dto] ?? null);
	}

	/** @internal Reserve root ownership for a pending created DTO until reconciliation or rollback. */
	public function reserve(object $dto, Record $record): void
	{
		$this->assertSameRoot($dto, $record);
		$this->reserved[$dto] = $record;
	}

	/** @internal Release pending creation reservations after rollback or before reconciliation. */
	public function releaseReservations(): void
	{
		$this->reserved = new WeakMap();
	}

	/** @internal Enforce that an already-tracked object cannot switch root record, key, or collection. */
	public function assertSameRoot(object $dto, Record|Key|CollectionInterface $candidate): void
	{
		$root = $this->trackedOrReservedRoot($dto);
		if ($root === null) {
			return;
		}
		$matches = match (true) {
			$candidate instanceof Record => $root === $candidate,
			$candidate instanceof Key => $root->collection === $candidate->getCollection()
				&& $root->hasKey()
				&& $root->key()->getValues() === $candidate->getValues(),
			default => $root->collection === $candidate,
		};
		if (! $matches) {
			$target = match (true) {
				$candidate instanceof Record => $candidate->collection->getName(),
				$candidate instanceof Key => $candidate->getCollection()->getName(),
				default => $candidate->getName(),
			};

			throw new InvalidArgumentException("Conflicting identity: object already tracked for '{$root->collection->getName()}' cannot be attached to '{$target}'.");
		}
	}

	/**
	 * @internal Entry point for RepresentationAttacher.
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
		$root = $sources[$schema->getRepresentedSourceKey()] ?? null;
		if ($root !== null) {
			$this->assertSameRoot($dto, $root);
		}
		$tracked = new TrackedRepresentation($schema, $sources, $properties);
		if (($state = $this->activeSavepoint()) !== null && ! isset($state[$dto])) {
			$state[$dto] = ['prev' => $this->representations[$dto] ?? false];
		}
		$this->installAttachment($dto, $tracked);
		$this->store?->bind($tracked->rootRecord(), $dto, new ResultContext(
			$fieldBindings ?? $tracked->schema->fieldBindings(),
			$tracked->recordsBySourceKey,
			$computed,
			$tracked->relationBaselines,
		));

		return $tracked;
	}

	/**
	 * @internal Replace an already-tracked DTO's baseline atomically while preserving its root and existing context bindings.
	 * @param array<string, array{int|string, string}> $fieldBindings
	 * @param array<string, mixed> $computed
	 */
	public function replaceTracked(
		object $dto,
		TrackedRepresentation $tracked,
		array $fieldBindings = [],
		array $computed = [],
	): TrackedRepresentation {
		$this->assertSameRoot($dto, $tracked->rootRecord());
		if (($state = $this->activeSavepoint()) !== null && ! isset($state[$dto])) {
			$state[$dto] = ['prev' => $this->representations[$dto] ?? false];
		}
		$this->installAttachment($dto, $tracked);
		$this->syncContext($dto, $tracked, $fieldBindings, $computed);

		return $tracked;
	}

	/**
	 * @internal Keep contextual scalar bindings, computed values, and relation membership aligned with this baseline.
	 * @param array<string, array{int|string, string}> $fields
	 * @param array<string, mixed> $values
	 */
	public function syncContext(object $dto, TrackedRepresentation $tracked, array $fields = [], array $values = []): void
	{
		$record = $tracked->rootRecord();
		$entry = $record->context($dto);
		if (! $entry instanceof ResultContext) {
			return;
		}
		$next = $entry->withBindings($fields, $values, $tracked->relationBaselines);
		if ($next !== $entry) {
			$this->store?->bind($record, $dto, $next);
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
		if (($state = $this->activeSavepoint()) !== null) {
			$saved = $state[$tracked] ?? [];
			$saved['relations'][$relation] ??= $tracked->relationBaselines[$relation] ?? false;
			$state[$tracked] = $saved;
		}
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
		$this->syncContext($dto, $tracked);
	}

	/** Exclui a representação de sync/reconciliação automática, preservando a identidade conhecida do Record. */
	public function ignore(object $dto): void
	{
		$tracked = $this->representations[$dto] ?? null;
		if ($tracked === null || $tracked->ignored) {
			return;
		}
		if (($state = $this->activeSavepoint()) !== null) {
			$saved = $state[$tracked] ?? [];
			$saved['ignored'] ??= $tracked->ignored;
			$state[$tracked] = $saved;
		}
		$tracked->ignored = true;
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

	/** @return WeakMap<object, array<string, mixed>>|null */
	private function activeSavepoint(): ?WeakMap
	{
		if ($this->store === null || ! $this->store->inAtomic()) {
			return null;
		}

		return $this->store->savepoint(
			'projection:' . spl_object_id($this),
			static fn (): WeakMap => new WeakMap(),
			static function (WeakMap $parent, WeakMap $child): void {
				foreach ($child as $key => $entry) {
					$existing = $parent[$key] ?? [];
					if (isset($entry['prev']) && ! isset($existing['prev'])) {
						$existing['prev'] = $entry['prev'];
					}
					if (isset($entry['ignored']) && ! isset($existing['ignored'])) {
						$existing['ignored'] = $entry['ignored'];
					}
					if (isset($entry['relations'])) {
						$existing['relations'] = ($existing['relations'] ?? []) + $entry['relations'];
					}
					$parent[$key] = $existing;
				}
			},
			function (WeakMap $state): void {
				foreach ($state as $key => $entry) {
					if (isset($entry['relations'])) {
						assert($key instanceof TrackedRepresentation);
						foreach ($entry['relations'] as $relation => $previous) {
							if ($previous === false) {
								unset($key->relationBaselines[$relation]);
							} else {
								$key->relationBaselines[$relation] = $previous;
							}
						}
					}
					if (isset($entry['ignored'])) {
						assert($key instanceof TrackedRepresentation);
						$key->ignored = $entry['ignored'];
					}
					if (isset($entry['prev'])) {
						$this->installAttachment($key, $entry['prev'] === false ? null : $entry['prev']);
					}
				}
			},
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
	public function participating(?SyncObservationInterface $evidence = null): iterable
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
