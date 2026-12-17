<?php

declare(strict_types=1);

namespace ON\Data\Repository;

use Closure;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;

/**
 * The owner query and its flush share one operation and one set of visibility rules.
 * Hooks may stage companion records outside the submitted relation graph.
 */
final class WriteScopePlan
{
	/** @var array<int, list<Scope>> */
	private array $nested = [];

	/**
	 * @internal Construct through QueryScopePlanner::planForWrite().
	 * @param iterable<CollectionInterface> $collections
	 * @param Closure(CollectionInterface): list<Scope> $resolveNested
	 */
	public function __construct(
		public readonly OperationContext $context,
		public readonly ScopeContext $scopes,
		iterable $collections,
		private readonly Closure $resolveNested,
	) {
		foreach ($collections as $collection) {
			$this->nested[spl_object_id($collection)] = $scopes->activeFor($collection);
		}
	}

	/** @return list<Scope> */
	public function forEffect(RowEffect $effect): array
	{
		$collection = $effect->collection;
		$record = $effect->record;
		if ($collection === $this->context->collection && $record !== null
			&& ! isset($this->context->recordParents[$record->getStateHash()])
			&& ($this->context->key === null || $record->getKey()?->equals($this->context->key))) {
			return $this->scopes->activeForRoot($collection);
		}

		return $this->nested[spl_object_id($collection)] ??= ($this->resolveNested)($collection);
	}
}
