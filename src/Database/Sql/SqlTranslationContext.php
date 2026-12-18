<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql;

use InvalidArgumentException;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\CollectionFieldSource;
use ON\Data\Query\DerivedSelectQuery;
use ON\Data\Query\Exception\RecursiveScopeException;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\FunctionCallExpression;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\QueryFunction\FunctionCompilationException;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;

/**
 * @internal
 */
final class SqlTranslationContext
{
	/**
	 * @var array<int, string>
	 */
	private array $aliases = [];

	private int $nextJoinAlias = 0;

	/** @var array<int, true> */
	private array $activeFunctions = [];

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

	public function __construct(
		private readonly ?SelectQuery $root = null,
		private readonly ?FieldSourceInterface $outerSource = null,
		private readonly ?string $outerQualifier = null,
	) {
	}

	public function root(): ?SelectQuery
	{
		return $this->root;
	}

	public function isOuterSource(FieldSourceInterface $source): bool
	{
		if ($this->outerSource === null) {
			return false;
		}

		if ($source === $this->outerSource) {
			return true;
		}

		return $this->outerSource instanceof CollectionFieldSource
			&& $source instanceof CollectionFieldSource
			&& $source->getCollection() === $this->outerSource->getCollection();
	}

	public function outerQualifier(): ?string
	{
		return $this->outerQualifier;
	}

	public function unsupported(string $reason): UnsupportedQueryException
	{
		if ($this->root instanceof SelectQuery) {
			return UnsupportedQueryException::forQuery($this->root, $reason);
		}

		return UnsupportedQueryException::forReason($reason);
	}

	public function aliasFor(QuerySourceInterface $source): string
	{
		$id = spl_object_id($source);

		if (isset($this->aliases[$id])) {
			if ($source instanceof DerivedSelectQuery) {
				return $source->getAlias();
			}

			return $this->aliases[$id];
		}

		if ($source instanceof DerivedSelectQuery) {
			return $this->aliases[$id] = $source->getAlias();
		}

		if ($source instanceof SelectQuery) {
			return $this->aliases[$id] = 'q' . $this->nextQueryAlias++;
		}

		return $this->aliases[$id] = 'j' . $this->nextJoinAlias++;
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public function within(SelectQuery $query, callable $callback): mixed
	{
		if ($this->contains($query)) {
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

	public function assertAccessible(FieldRef $field): void
	{
		$source = $field->getSource();
		if (! $source instanceof QuerySourceInterface || ! in_array($source->getQuery(), $this->stack, true)) {
			throw $this->unsupported(sprintf(
				"Field '%s' is referenced outside the active query scope.",
				$field->getName(),
			));
		}
	}

	public function assertSourceAccessible(QuerySourceInterface $source): void
	{
		foreach ($this->stack as $query) {
			if ($query === $source || $query->getFrom() === $source) {
				return;
			}
		}

		throw $this->unsupported('Source field is referenced outside the active query scope.');
	}

	public function contains(SelectQuery $query): bool
	{
		return in_array($query, $this->stack, true);
	}

	/** @param callable(): SqlFragment $compile */
	public function withinFunction(FunctionCallExpression $expression, callable $compile): SqlFragment
	{
		$id = spl_object_id($expression);
		if (isset($this->activeFunctions[$id])) {
			throw FunctionCompilationException::recursion($expression->getFunction());
		}

		$this->activeFunctions[$id] = true;

		try {
			return $compile();
		} finally {
			unset($this->activeFunctions[$id]);
		}
	}

	public function isAncestor(SelectQuery $query): bool
	{
		return $this->stack !== [] && in_array($query, array_slice($this->stack, 0, -1), true);
	}

	public function isCurrent(SelectQuery $query): bool
	{
		return $this->stack !== [] && $query === $this->stack[array_key_last($this->stack)];
	}
}
