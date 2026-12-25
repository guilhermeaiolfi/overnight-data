<?php

declare(strict_types=1);

namespace ON\Data\Query;

use Closure;
use LogicException;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Query\Relation\RelationRef;
use SplObjectStorage;

/**
 * Frozen anchor map for one rebind operation.
 *
 * Explicit pairs anchor a source tree. Unmapped {@see RelationRef} instances
 * beneath an anchored query or parent resolve to the same-named cached child on
 * that counterpart. Sources with no anchored ancestor stay unchanged.
 */
final class SourceMap
{
	/** @var SplObjectStorage<QuerySourceInterface, QuerySourceInterface> */
	private SplObjectStorage $sources;

	/** @var array<int, array<int, QuerySourceInterface>> Reference and structural role => actual execution source. */
	private array $intermediates = [];

	/**
	 * @param SplObjectStorage<QuerySourceInterface, QuerySourceInterface> $sources
	 * @param array<int, true> $activeQueries
	 */
	private function __construct(
		SplObjectStorage $sources,
		private readonly ?Closure $onField = null,
		private readonly ?Closure $onQuery = null,
		private readonly array $activeQueries = [],
	) {
		$this->sources = $sources;
	}

	/** @internal Inspect all references while preparing an execution copy. */
	public static function inspecting(Closure $onField, Closure $onQuery): self
	{
		return new self(new SplObjectStorage(), $onField, $onQuery);
	}

	public function field(QuerySourceInterface $source, string $name, ?CollectionInterface $owner = null): void
	{
		$this->onField?->__invoke($source, $name, $owner);
	}

	public function query(SelectQuery $query): void
	{
		$this->onQuery?->__invoke($query);
	}

	/** @internal Preserve the active path across a recursive query rebind. */
	public function enterQuery(SelectQuery $query): self
	{
		$id = spl_object_id($query);
		if (isset($this->activeQueries[$id])) {
			throw UnsupportedQueryException::forQuery($query, 'Cyclic query references are not supported.');
		}

		$active = $this->activeQueries;
		$active[$id] = true;

		$map = new self($this->sources, $this->onField, $this->onQuery, $active);
		$map->intermediates = $this->intermediates;

		return $map;
	}

	/** @internal Loader-generated key matches are not caller-selected fields. */
	public function withoutFieldInspection(): self
	{
		$map = new self($this->sources, null, $this->onQuery, $this->activeQueries);
		$map->intermediates = $this->intermediates;

		return $map;
	}

	public function isInspecting(): bool
	{
		return $this->onQuery !== null;
	}

	public static function empty(): self
	{
		return new self(new SplObjectStorage());
	}

	public static function of(QuerySourceInterface $from, QuerySourceInterface $to): self
	{
		$sources = new SplObjectStorage();
		$sources[$from] = $to;

		return new self($sources);
	}

	public function remap(QuerySourceInterface $source): QuerySourceInterface
	{
		if ($this->sources->contains($source)) {
			return $this->sources[$source];
		}

		if ($source instanceof RelationRef) {
			return $this->resolveRelation($source);
		}

		return $source;
	}

	public function with(QuerySourceInterface $from, QuerySourceInterface $to): self
	{
		$sources = clone $this->sources;
		$sources[$from] = $to;

		$map = clone $this;
		$map->sources = $sources;

		return $map;
	}

	/** @internal Bind only this reference, so two aliases can use the same definition independently. */
	public function withIntermediate(QuerySourceInterface $from, RelationInterface $role, QuerySourceInterface $to): self
	{
		$map = clone $this;
		$map->intermediates[spl_object_id($from)][spl_object_id($role)] = $to;

		return $map;
	}

	public function intermediate(QuerySourceInterface $from, RelationInterface $role): ?QuerySourceInterface
	{
		return $this->intermediates[spl_object_id($from)][spl_object_id($role)] ?? null;
	}

	/**
	 * Resolve an unmapped relation under the nearest anchored ancestor.
	 *
	 * Does not copy branch configuration — {@see RelationRef::rebind()} owns that.
	 */
	private function resolveRelation(RelationRef $relation): QuerySourceInterface
	{
		$parent = $relation->getParentRelation();

		if ($parent !== null) {
			$parentCounterpart = $this->remap($parent);

			if ($parentCounterpart === $parent) {
				return $relation;
			}

			return $this->relationChild($parentCounterpart, $relation);
		}

		$query = $relation->getQuery();
		$queryCounterpart = $this->remap($query);

		if ($queryCounterpart === $query) {
			return $relation;
		}

		return $this->relationChild($queryCounterpart, $relation);
	}

	private function relationChild(QuerySourceInterface $parent, RelationRef $relation): RelationRef
	{
		if ($parent instanceof SelectQuery || $parent instanceof RelationRef) {
			return $parent->relation($relation->getDefinition()->getName(), $relation->getAlias());
		}

		throw new LogicException(sprintf(
			'Cannot resolve relation "%s" under remounted source of type %s.',
			$relation->getName(),
			$parent::class,
		));
	}
}
