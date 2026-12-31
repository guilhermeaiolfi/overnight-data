<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation;

use function array_values;
use BackedEnum;
use DateTimeInterface;
use function is_object;
use LogicException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\ResolvedMember;
use ON\Data\ORM\Sync\SyncObservationInterface;
use ON\Data\Query\Result\RecordRepresentation;
use ON\Data\Query\Result\RelationBinding;
use ON\Data\Record\Record;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\RepresentationSchema;
use WeakMap;

/**
 * Tracks writable projections for one session by DTO identity without keeping DTOs alive.
 *
 * Each managed read collects its own changes until the session publishes them.
 * Sync and reconciliation use the same participation rules over the tracked DTOs.
 */
final class RepresentationTracker
{
	/** @var WeakMap<object, RecordRepresentation> */
	private WeakMap $representations;

	/** @var array<array-key, WeakMap<object, true>>|null Built on the first owner lookup. */
	private ?array $byOwner = null;

	/** @var WeakMap<object, true> */
	private WeakMap $ignored;

	public function __construct(private readonly ?self $parent = null)
	{
		$this->representations = new WeakMap();
		$this->ignored = new WeakMap();
	}

	/** @internal Publish a successful read without invoking mapping or user code. */
	public function merge(self $pending): void
	{
		foreach ($pending->representations as $dto => $view) {
			$this->attach($dto, $view);
		}
		foreach ($pending->ignored as $dto => $_) {
			$this->ignored[$dto] = true;
		}
	}

	/** @internal Resolve a candidate in the same scope at attachment and sync. */
	public static function unselectedWritableField(RepresentationSchema $schema, string $path, mixed $value): ?FieldInterface
	{
		if ($schema->hasPath($path) || str_contains($path, '.')) {
			return null;
		}

		$resolved = ($schema->getOrigin() ?? $schema->getCollection())->resolveMember($path);
		if (! $resolved instanceof ResolvedMember || ! $resolved->writable || ! $resolved->member instanceof FieldInterface) {
			return null;
		}

		$field = $resolved->member;
		if ($schema->getCollection()->hasRelation($path)
			&& ((is_object($value) && ! $value instanceof DateTimeInterface && ! $value instanceof BackedEnum)
				|| (is_array($value) && $field->getType() !== 'json'))) {
			return null;
		}

		return $field->isHidden() ? null : $field;
	}

	/** @internal Register a validated attachment without running user code. */
	public function attach(object $dto, RecordRepresentation $tracked): void
	{
		if (! isset($this->representations[$dto])) {
			$this->byOwner = null;
		}
		$this->representations[$dto] = $tracked;
	}

	/** @return iterable<object, RecordRepresentation> */
	public function getProjections(Record $owner): iterable
	{
		if ($this->byOwner === null) {
			$this->byOwner = [];
			foreach ($this->representations as $dto => $tracked) {
				$this->byOwner[$tracked->getRootRecord()->getIdentity()] ??= new WeakMap();
				$this->byOwner[$tracked->getRootRecord()->getIdentity()][$dto] = true;
			}
		}

		foreach ($this->byOwner[$owner->getIdentity()] ?? [] as $dto => $_) {
			$tracked = $this->representations[$dto];
			if (! $this->isIgnored($dto)) {
				yield $dto => $tracked;
			}
		}
	}

	/**
	 * Record the mapped baseline and the corresponding contextual selection.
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
		$tracked = $this->getRepresentation($dto) ?? throw new LogicException('Relation owner is not attached.');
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
		if (! $singular && $tracked->getSchema()->hasRelation($relation)
			&& $tracked->getSchema()->getRelation($relation)->getOccurrenceSource() !== null) {
			$entry['occurrences'] = [];
		}
		$relations = $tracked->getRelations();
		$relations[$relation] = RelationBinding::fromObservation($entry);
		$this->attach($dto, $tracked->withBindings(relations: $relations));
	}

	public function ignore(object $dto): void
	{
		if ($this->getRepresentation($dto) !== null) {
			$this->ignored[$dto] = true;
		}
	}

	public function isIgnored(object $dto): bool
	{
		return isset($this->ignored[$dto]) || ($this->parent?->isIgnored($dto) ?? false);
	}

	/** @return array<array-key, array{Record, Record}> Occurrence and destination by occurrence identity. */
	public function getOccurrences(array $items): array
	{
		$occurrences = [];
		foreach ($items as $item) {
			$tracked = is_object($item) ? $this->getRepresentation($item) : null;
			$occurrence = $tracked?->getOccurrence();
			if ($occurrence !== null) {
				$occurrences[$occurrence->getIdentity()] = [$occurrence, $tracked->getRootRecord()];
			}
		}

		return $occurrences;
	}

	public function getRecord(object $dto): ?Record
	{
		return $this->getRepresentation($dto)?->getRootRecord();
	}

	public function getRepresentation(object $dto): ?RecordRepresentation
	{
		return $this->representations[$dto] ?? $this->parent?->getRepresentation($dto);
	}

	/**
	 * Single participation criterion per phase, iterating the WeakMap once (no intermediate lists, no seen map):
	 * - eligible (!ignored): participates in scalars and relations (includeRelations: true);
	 * - ignored present in $evidence: participates in scalars only for this attempt (includeRelations: false).
	 *
	 * @return iterable<object, array{tracked: RecordRepresentation, includeRelations: bool}>
	 */
	public function participating(?SyncObservationInterface $evidence = null): iterable
	{
		foreach ($this->representations as $dto => $tracked) {
			if (! $this->isIgnored($dto)) {
				yield $dto => ['tracked' => $tracked, 'includeRelations' => true];

				continue;
			}
			if ($evidence?->isExplicitUpdate($dto)) {
				yield $dto => ['tracked' => $tracked, 'includeRelations' => false];
			}
		}
	}
}
