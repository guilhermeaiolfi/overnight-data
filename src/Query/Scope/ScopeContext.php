<?php

declare(strict_types=1);

namespace ON\Data\Query\Scope;

use BackedEnum;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\MembershipCollectionsInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Query\Condition\ConditionList;
use ON\Data\Query\Join;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\Tag\TagSet;

final readonly class ScopeContext
{
	/**
	 * @var list<string>
	 */
	private array $excluded;

	/**
	 * @param list<BackedEnum|string> $excluded
	 */
	public function __construct(
		private ScopeSet $scopes,
		array $excluded = [],
	) {
		$normalized = [];
		$seen = [];

		foreach ($excluded as $pattern) {
			$value = TagSet::normalizePattern($pattern);

			if (! isset($seen[$value])) {
				$seen[$value] = true;
				$normalized[] = $value;
			}
		}

		$this->excluded = $normalized;
	}

	public static function empty(): self
	{
		return new self(ScopeSet::empty());
	}

	public static function fromSet(?ScopeSet $scopes): self
	{
		return $scopes === null ? self::empty() : new self($scopes);
	}

	public function getScopes(): ScopeSet
	{
		return $this->scopes;
	}

	/**
	 * @return list<string>
	 */
	public function getExcludedPatterns(): array
	{
		return $this->excluded;
	}

	public function isEmpty(): bool
	{
		return $this->scopes->isEmpty() && $this->excluded === [];
	}

	public function without(BackedEnum|string ...$patterns): self
	{
		if ($patterns === []) {
			throw new InvalidArgumentException('At least one scope pattern is required.');
		}

		return new self($this->scopes, array_merge($this->excluded, $patterns));
	}

	public function mergeWith(self $child): self
	{
		if (! $this->scopes->isEmpty() && ! $child->scopes->isEmpty() && $this->scopes !== $child->scopes) {
			throw new InvalidArgumentException('Cannot embed a query with a conflicting ScopeSet inside another scoped query.');
		}

		$scopes = ! $this->scopes->isEmpty() ? $this->scopes : $child->scopes;

		return new self($scopes, array_merge($this->excluded, $child->excluded));
	}

	/**
	 * @return list<Scope>
	 */
	public function activeFor(CollectionInterface $collection): array
	{
		$scopes = $this->scopes->forCollection($collection);

		if ($scopes === [] || $this->excluded === []) {
			return $scopes;
		}

		$active = [];

		foreach ($scopes as $scope) {
			if ($scope->required || ! $this->isExcluded($scope->name)) {
				$active[] = $scope;
			}
		}

		return $active;
	}

	public function hasActiveFor(CollectionInterface $collection): bool
	{
		return $this->activeFor($collection) !== [];
	}

	public function restrictsMembership(CollectionInterface $collection): bool
	{
		foreach ($this->activeFor($collection) as $scope) {
			if ($scope->restrictsMembership) {
				return true;
			}
		}

		return false;
	}

	public function restrictsRelation(RelationInterface $relation): bool
	{
		$collections = $relation instanceof MembershipCollectionsInterface
			? $relation->getMembershipCollections()
			: [$relation->getCollection()];

		foreach ($collections as $collection) {
			if ($this->restrictsMembership($collection)) {
				return true;
			}
		}

		return false;
	}

	public function conditionsFor(SelectQuery|Join $source): ConditionList
	{
		$list = new ConditionList();

		if ($source instanceof SelectQuery && $source->isDerivedSource()) {
			return $list;
		}

		foreach ($this->activeFor($source->getCollection()) as $scope) {
			$list->add($scope->condition($source), $scope->name);
		}

		return $list;
	}

	private function isExcluded(string $scopeName): bool
	{
		foreach ($this->excluded as $pattern) {
			if (TagSet::matchesPattern($scopeName, $pattern)) {
				return true;
			}
		}

		return false;
	}
}
