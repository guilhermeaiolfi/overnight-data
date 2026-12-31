<?php

declare(strict_types=1);

namespace ON\Data\ORM\Sync;

use function array_key_exists;
use function array_values;
use function is_array;
use LogicException;
use ON\Data\ORM\Representation\RepresentationTracker;
use ON\Data\Query\Result\RelationBinding;
use ON\Data\Record\Record;
use ON\Data\Schema\FieldNode;
use WeakMap;

/**
 * Snapshot of values observed per representation and path during synchronization.
 *
 * The synchronizer records values and links and closes the capture before returning changes.
 * The reconciler reads SyncObservationInterface to distinguish edits made after capture (MEM-005).
 */
final class SyncObservationSnapshot implements SyncObservationInterface
{
	/** @var WeakMap<object, true> */
	private WeakMap $explicitUpdates;

	/** @var WeakMap<object, array<string, mixed>> */
	private WeakMap $scalars;

	/** @var WeakMap<object, array<string, mixed>> */
	private WeakMap $relations;
	/** @var array<array-key, array<string, true>> Selected or discovered relations across projections. */
	private array $observed = [];

	/** @var WeakMap<object, array<string, FieldNode>> */
	private WeakMap $extendedFields;

	/** @var WeakMap<object, array<string, RelationBinding>> */
	private WeakMap $bindings;

	/** @var list<CreatedDto> */
	private array $createdDtos = [];

	/** @var array<int, CreatedDto> */
	private array $discoveredDtos = [];

	/** @var WeakMap<object, array<string, mixed>> */
	private WeakMap $equivalent;

	private bool $closed = false;

	public function __construct()
	{
		$this->explicitUpdates = new WeakMap();
		$this->equivalent = new WeakMap();
		$this->scalars = new WeakMap();
		$this->relations = new WeakMap();
		$this->bindings = new WeakMap();
		$this->extendedFields = new WeakMap();
	}

	/** @param array<string, mixed> $values */
	public function recordEquivalent(object $dto, array $values): void
	{
		$this->assertOpen();
		$this->equivalent[$dto] = $values;
	}

	public function acceptEquivalent(RepresentationTracker $tracker): void
	{
		foreach ($this->equivalent as $dto => $values) {
			$view = $tracker->getRepresentation($dto);
			if ($view !== null) {
				$tracker->attach($dto, $view->withBindings(values: $values));
			}
		}
	}

	public function recordExplicitUpdate(object $dto): void
	{
		$this->assertOpen();
		$this->explicitUpdates[$dto] = true;
	}

	public function isExplicitUpdate(object $dto): bool
	{
		return isset($this->explicitUpdates[$dto]);
	}

	/** @param array<string, mixed> $values */
	public function recordScalars(object $dto, array $values): void
	{
		$this->assertOpen();
		$this->scalars[$dto] = $values;
	}

	public function recordRelation(object $dto, string $relationPath, mixed $value, Record $owner, string $name): void
	{
		$this->assertOpen();
		$this->observed[$owner->getIdentity()][$name] = true;
		$this->relations[$dto] ??= [];
		$this->relations[$dto][$relationPath] = is_array($value) ? array_values($value) : $value;
	}

	public function observes(Record $owner, string $name): bool
	{
		return isset($this->observed[$owner->getIdentity()][$name]);
	}

	/** @var array<array-key, array<string, list<Record>>> */
	private array $replacements = [];

	/** @param list<Record> $targets */
	public function recordReplacement(Record $owner, string $relation, array $targets): void
	{
		$this->assertOpen();
		$this->replacements[$owner->getIdentity()][$relation] = $targets;
	}

	/** @return list<Record>|null */
	public function replacementOrder(Record $owner, string $relation): ?array
	{
		return $this->replacements[$owner->getIdentity()][$relation] ?? null;
	}

	public function observedScalars(object $dto): bool
	{
		return isset($this->scalars[$dto]);
	}

	public function hasScalar(object $dto, string $path): bool
	{
		return isset($this->scalars[$dto]) && array_key_exists($path, $this->scalars[$dto]);
	}

	public function scalar(object $dto, string $path): mixed
	{
		return $this->scalars[$dto][$path] ?? null;
	}

	public function getScalars(object $dto): array
	{
		return $this->scalars[$dto] ?? [];
	}

	public function hasRelation(object $dto, string $relationPath): bool
	{
		return isset($this->relations[$dto]) && array_key_exists($relationPath, $this->relations[$dto]);
	}

	public function relation(object $dto, string $relationPath): mixed
	{
		return $this->relations[$dto][$relationPath] ?? null;
	}

	/** @param array<string, FieldNode> $fields */
	public function recordExtendedFields(object $dto, array $fields): void
	{
		$this->assertOpen();
		if ($fields !== []) {
			$this->extendedFields[$dto] = $fields;
		}
	}

	/** @return array<string, FieldNode> */
	public function extendedFields(object $dto): array
	{
		return $this->extendedFields[$dto] ?? [];
	}

	public function recordBinding(object $dto, string $property, RelationBinding $binding): void
	{
		$this->assertOpen();
		$this->bindings[$dto] ??= [];
		$this->bindings[$dto][$property] = $binding;
	}

	/**
	 * @param array<int, CreatedDto> $discoveredDtos
	 * @param array<int, CreatedDto> $explicitCreations
	 */
	public function close(array $discoveredDtos, array $explicitCreations = []): void
	{
		$this->assertOpen();
		$this->discoveredDtos = $discoveredDtos;
		$this->createdDtos = [...$discoveredDtos, ...$explicitCreations];
		$this->closed = true;
	}

	/** @return array<int, CreatedDto> */
	public function discoveredDtos(): array
	{
		return $this->discoveredDtos;
	}

	public function createdDtos(): array
	{
		return $this->createdDtos;
	}

	private function assertOpen(): void
	{
		if ($this->closed) {
			throw new LogicException('Synchronization observation is already closed.');
		}
	}

	public function getRelationBindings(object $dto): array
	{
		return $this->bindings[$dto] ?? [];
	}
}
