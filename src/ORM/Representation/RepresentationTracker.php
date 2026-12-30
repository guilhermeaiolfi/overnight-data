<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation;

use function is_object;
use LogicException;
use ON\Data\ORM\Sync\SyncObservationInterface;
use ON\Data\Query\Result\RecordRepresentation;
use ON\Data\Query\Result\RelationBinding;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RepresentationSchema;
use function spl_object_id;
use function sprintf;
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

	/** @var WeakMap<Record, WeakMap<object, true>>|null Built on the first owner lookup. */
	private ?WeakMap $byOwner = null;

	public function __construct(
		private readonly ?RecordStore $store = null,
	) {
		$this->representations = new WeakMap();
	}

	/**
	 * @internal Entry point for RepresentationAttacher.
	 * @param array<int|string, Record> $sources
	 * @param array<array-key, mixed> $properties Mapped values to compare with subsequent edits.
	 * @param array<string, FieldNode> $fieldBindings Paths available through this context.
	 */
	public function attach(
		object $dto,
		RepresentationSchema $schema,
		array $sources,
		array $properties,
		array $fieldBindings = [],
		array $computed = [],
	): TrackedRepresentation {
		$tracked = new TrackedRepresentation($schema, $sources, $properties, $fieldBindings, $computed);
		$previous = $this->representations[$dto] ?? null;
		if ($previous !== null && $previous->getRootRecord() !== $tracked->getRootRecord()) {
			throw new LogicException(sprintf(
				"A tracked object cannot be reassigned from '%s' to '%s'.",
				$previous->getRootRecord()->getKey()?->getDebugString() ?? $previous->getRootRecord()->collection->getName(),
				$tracked->getRootRecord()->getKey()?->getDebugString() ?? $tracked->getRootRecord()->collection->getName(),
			));
		}
		if (($state = $this->activeSavepoint()) !== null && ! isset($state[$dto])) {
			$state[$dto] = ['prev' => $previous ?? false];
		}
		$this->installAttachment($dto, $tracked);

		return $tracked;
	}

	/**
	 * @internal Keep the tracked RecordRepresentation aligned with confirmed scalars, computed values, and relation membership.
	 * @param array<string, FieldNode> $fields
	 * @param array<string, mixed> $values
	 */
	public function syncRepresentation(TrackedRepresentation $tracked, array $fields = [], array $values = []): void
	{
		$next = $tracked->representation->withBindings(
			$fields,
			$values,
			self::relationBindings($tracked->relationBaselines),
			$tracked->schema,
		);
		if ($next !== $tracked->representation) {
			if (($state = $this->activeSavepoint()) !== null) {
				$saved = $state[$tracked] ?? [];
				$saved['representation'] ??= $tracked->representation;
				$state[$tracked] = $saved;
			}
			$tracked->representation = $next;
		}
	}

	/**
	 * @param array<string, array{coverage: RelationCoverage, members: list<Record>, singular: bool, filtered: bool, orderSpec: ?string, relationName?: string, storesRecords?: bool, memberClass?: class-string, occurrences?: array<int, array{Record, Record}>}> $baselines
	 * @return array<string, RelationBinding>
	 */
	private static function relationBindings(array $baselines): array
	{
		$bindings = [];
		foreach ($baselines as $path => $entry) {
			$bindings[$path] = new RelationBinding(
				many: ! $entry['singular'],
				members: $entry['members'],
				coverage: $entry['coverage'],
			);
		}

		return $bindings;
	}

	/** @return iterable<object, TrackedRepresentation> */
	public function getProjections(Record $owner): iterable
	{
		if ($this->byOwner === null) {
			$this->byOwner = new WeakMap();
			foreach ($this->representations as $dto => $tracked) {
				$this->byOwner[$tracked->getRootRecord()] ??= new WeakMap();
				$this->byOwner[$tracked->getRootRecord()][$dto] = true;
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
		$detachedMembers = [];
		foreach ($members as $member) {
			$detachedMembers[] = $member;
		}
		$entry = [
			'coverage' => $coverage,
			'members' => $detachedMembers,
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
			$entry['occurrences'] = $this->getOccurrences($mappedItems);
		}
		$tracked->relationBaselines[$relation] = $entry;
		$this->syncRepresentation($tracked);
	}

	/** Exclude the representation from automatic sync/reconciliation while preserving the known Record identity. */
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
				unset($this->byOwner[$this->representations[$dto]->getRootRecord()][$dto]);
			}
			if ($tracked !== null) {
				$this->byOwner[$tracked->getRootRecord()] ??= new WeakMap();
				$this->byOwner[$tracked->getRootRecord()][$dto] = true;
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
					if (isset($entry['representation']) && ! isset($existing['representation'])) {
						$existing['representation'] = $entry['representation'];
					}
					if (isset($entry['relations'])) {
						$existing['relations'] = ($existing['relations'] ?? []) + $entry['relations'];
					}
					$parent[$key] = $existing;
				}
			},
			function (WeakMap $state): void {
				foreach ($state as $key => $entry) {
					if (isset($entry['representation'])) {
						assert($key instanceof TrackedRepresentation);
						$key->representation = $entry['representation'];
					}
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
	public function getOccurrences(array $items): array
	{
		$occurrences = [];
		foreach ($items as $item) {
			$tracked = is_object($item) ? $this->getTracked($item) : null;
			if ($tracked?->occurrence !== null) {
				$occurrences[spl_object_id($tracked->occurrence)] = [$tracked->occurrence, $tracked->getRootRecord()];
			}
		}

		return $occurrences;
	}

	public function getRecord(object $dto): ?Record
	{
		return isset($this->representations[$dto]) ? $this->representations[$dto]->getRootRecord() : null;
	}

	public function getRepresentation(object $dto): ?RecordRepresentation
	{
		return isset($this->representations[$dto]) ? $this->representations[$dto]->representation : null;
	}

	public function getTracked(object $dto): ?TrackedRepresentation
	{
		return $this->representations[$dto] ?? null;
	}

	/**
	 * Single participation criterion per phase, iterating the WeakMap once (no intermediate lists, no seen map):
	 * - eligible (!ignored): participates in scalars and relations (includeRelations: true);
	 * - ignored present in $evidence: participates in scalars only for this attempt (includeRelations: false).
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
