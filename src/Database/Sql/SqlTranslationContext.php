<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql;

use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Query\CollectionFieldSource;
use ON\Data\Query\DerivedSelectQuery;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\FunctionCallExpression;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\QueryFunction\FunctionCompilationException;
use ON\Data\Query\QuerySourceInterface;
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

	/**
	 * @var array<int, int>
	 */
	private array $nextJoinAlias = [];

	/** @var array<int, true> */
	private array $activeFunctions = [];

	private int $nextQueryAlias = 0;

	/**
	 * @var list<SelectQuery>
	 */
	private array $stack = [];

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

		$queryId = spl_object_id($source->getQuery());
		$next = $this->nextJoinAlias[$queryId] ?? 0;
		$this->nextJoinAlias[$queryId] = $next + 1;

		return $this->aliases[$id] = 'j' . $next;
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
		$this->stack[] = $query;
		$this->aliases[$id] ??= 'q' . $this->nextQueryAlias++;
		$this->nextJoinAlias[$id] ??= 0;

		try {
			return $callback();
		} finally {
			array_pop($this->stack);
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
