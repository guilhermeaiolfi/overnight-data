<?php

declare(strict_types=1);

namespace ON\Data\Database\Query;

use InvalidArgumentException;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\DerivedSelectQuery;
use ON\Data\Query\Exception\RecursiveScopeException;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;

/**
 * @internal
 */
final class TranslationContext
{
	/**
	 * @var array<int, string>
	 */
	private array $aliases = [];

	private int $nextJoinAlias = 0;

	private int $nextQueryAlias = 0;

	/**
	 * @var list<SelectQuery>
	 */
	private array $stack = [];

	/**
	 * @var list<ScopeContext>
	 */
	private array $scopeStack = [];

	/**
	 * @var array<string, string>
	 */
	private array $activeScopes = [];

	public function aliasFor(QuerySourceInterface $source): string
	{
		if ($source instanceof DerivedSelectQuery) {
			return $source->getAlias();
		}

		return $this->aliases[spl_object_id($source)] ??= $source instanceof SelectQuery
			? 'q' . $this->nextQueryAlias++
			: 'j' . $this->nextJoinAlias++;
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public function within(SelectQuery $query, callable $callback): mixed
	{
		if (in_array($query, $this->stack, true)) {
			throw UnsupportedQueryException::forQuery(
				$query,
				'Cyclic query references are not supported.',
			);
		}

		$id = spl_object_id($query);
		$parentQuery = $this->stack === [] ? null : $this->stack[array_key_last($this->stack)];
		$parentScope = $this->scopeStack === [] ? null : $this->scopeStack[array_key_last($this->scopeStack)];

		try {
			$effectiveScope = $parentScope === null
				? $query->getScopeContext()
				: $parentScope->mergeWith(
					$query->getScopeContext(),
					preserveRoot: $parentQuery !== null && $parentQuery->isDerivedSource(),
				);
		} catch (InvalidArgumentException $exception) {
			throw UnsupportedQueryException::forQuery($query, $exception->getMessage());
		}

		$this->stack[] = $query;
		$this->scopeStack[] = $effectiveScope;
		$this->aliases[$id] ??= 'q' . $this->nextQueryAlias++;

		try {
			return $callback();
		} finally {
			array_pop($this->scopeStack);
			array_pop($this->stack);
		}
	}

	public function scopeContext(): ScopeContext
	{
		return $this->scopeStack === []
			? ScopeContext::empty()
			: $this->scopeStack[array_key_last($this->scopeStack)];
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public function withinScope(CollectionInterface $collection, Scope $scope, callable $callback, bool $root = false): mixed
	{
		$key = ($root ? 'root:' : 'nested:') . spl_object_id($collection) . ':' . $scope->name;
		$label = $collection->getName() . ':' . $scope->name;

		if (isset($this->activeScopes[$key])) {
			throw RecursiveScopeException::forCycle(
				$collection->getName(),
				$scope->name,
				[...array_values($this->activeScopes), $label],
			);
		}

		$this->activeScopes[$key] = $label;

		try {
			return $callback();
		} finally {
			unset($this->activeScopes[$key]);
		}
	}
}
