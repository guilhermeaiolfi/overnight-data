<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation;

use Closure;
use function is_object;
use LogicException;
use ON\Data\ORM\Sync\SyncObservation;
use ON\Data\ORM\Write\EntityRef;
use ON\Data\ORM\Write\WriteIntent;
use ON\Data\Record\Record;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use function spl_object_id;
use Throwable;
use WeakMap;

/**
 * Tracks writable projections for one session by DTO identity without keeping DTOs alive.
 *
 * Hydration registers projections atomically. Sync and reconciliation use the same
 * participation rules over the tracked DTOs.
 */
final class ProjectionTracker
{
	/** @var WeakMap<object, TrackedRepresentation> */
	private WeakMap $representations;

	/** @var WeakMap<Record, WeakMap<object, true>>|null Built on the first replacement. */
	private ?WeakMap $byOwner = null;

	/** @var list<object>|null */
	private ?array $attachedDuringRead = null;

	public function __construct()
	{
		$this->representations = new WeakMap();
	}

	public function atomicRead(Closure $read): void
	{
		if ($this->attachedDuringRead !== null) {
			throw new LogicException('Nested hydration is not supported.');
		}
		$this->attachedDuringRead = [];

		try {
			$read();
		} catch (Throwable $error) {
			foreach ($this->attachedDuringRead as $dto) {
				if ($this->byOwner !== null) {
					unset($this->byOwner[$this->representations[$dto]->rootRecord()][$dto]);
				}
				unset($this->representations[$dto]);
			}

			throw $error;
		} finally {
			$this->attachedDuringRead = null;
		}
	}

	/** Vincula uma TrackedRepresentation (com RepresentationSchema obrigatório) ao DTO. */
	public function attach(object $dto, TrackedRepresentation $tracked): void
	{
		if ($this->attachedDuringRead !== null && ! isset($this->representations[$dto])) {
			$this->attachedDuringRead[] = $dto;
		}
		if ($this->byOwner !== null) {
			if (isset($this->representations[$dto])) {
				unset($this->byOwner[$this->representations[$dto]->rootRecord()][$dto]);
			}
			$this->byOwner[$tracked->rootRecord()] ??= new WeakMap();
			$this->byOwner[$tracked->rootRecord()][$dto] = true;
		}
		$this->representations[$dto] = $tracked;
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
	 * Registra baseline/cobertura relacional apenas na representação (nunca em Record).
	 *
	 * @param list<Record> $members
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
	): void {
		$this->representations[$dto]->setRelationBaseline($relation, $coverage, $members, $singular, $filtered, $orderSpec, $relationName, $storesRecords);
	}

	/** Exclui a representação de sync/reconciliação automática, preservando a identidade conhecida do Record. */
	public function ignore(object $dto): void
	{
		if (isset($this->representations[$dto])) {
			$this->representations[$dto]->ignored = true;
		}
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
