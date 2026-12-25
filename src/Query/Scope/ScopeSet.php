<?php

declare(strict_types=1);

namespace ON\Data\Query\Scope;

use Closure;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;

final class ScopeSet
{
	/**
	 * @var array<int, list<Scope>>
	 */
	private array $scopesByCollection = [];

	/**
	 * Keep collection references alive so PHP never recycles an object id while this set exists.
	 *
	 * @var array<int, CollectionInterface>
	 */
	private array $collections = [];

	/** @var (Closure(CollectionInterface): list<Scope>)|null */
	private ?Closure $resolve = null;

	/**
	 * @internal Resolve additional collections at most once within this operation.
	 * @param Closure(CollectionInterface): list<Scope> $resolve
	 */
	public static function lazy(Closure $resolve): self
	{
		$set = new self();
		$set->resolve = $resolve;

		return $set;
	}

	public static function empty(): self
	{
		return new self();
	}

	public function with(CollectionInterface $collection, Scope $scope): self
	{
		$collection->assertBuilt('ScopeSet::with()');
		$id = spl_object_id($collection);

		foreach ($this->forCollection($collection) as $existing) {
			if ($existing->name === $scope->name) {
				throw new InvalidArgumentException(sprintf(
					"Scope '%s' is already registered for collection '%s'.",
					$scope->name,
					$collection->getName(),
				));
			}
		}

		$clone = clone $this;
		$clone->collections[$id] = $collection;
		$clone->scopesByCollection[$id][] = $scope;

		return $clone;
	}

	/**
	 * @return list<Scope>
	 */
	public function forCollection(CollectionInterface $collection): array
	{
		$collection->assertBuilt('ScopeSet::forCollection()');

		$id = spl_object_id($collection);
		if ($this->resolve !== null && ! isset($this->collections[$id])) {
			$this->scopesByCollection[$id] = ($this->resolve)($collection);
			$this->collections[$id] = $collection;
		}

		return $this->scopesByCollection[$id] ?? [];
	}

	public function isEmpty(): bool
	{
		return $this->resolve === null && $this->scopesByCollection === [];
	}
}
