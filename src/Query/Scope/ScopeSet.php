<?php

declare(strict_types=1);

namespace ON\Data\Query\Scope;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\RuntimeDefinition;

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

	public static function empty(): self
	{
		return new self();
	}

	public function with(CollectionInterface $collection, Scope $scope): self
	{
		RuntimeDefinition::assertBuilt($collection, 'ScopeSet::with()');
		$id = spl_object_id($collection);

		foreach ($this->scopesByCollection[$id] ?? [] as $existing) {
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
		RuntimeDefinition::assertBuilt($collection, 'ScopeSet::forCollection()');

		return $this->scopesByCollection[spl_object_id($collection)] ?? [];
	}

	public function isEmpty(): bool
	{
		return $this->scopesByCollection === [];
	}
}
