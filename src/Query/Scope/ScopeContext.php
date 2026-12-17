<?php

declare(strict_types=1);

namespace ON\Data\Query\Scope;

use BackedEnum;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\MembershipCollectionsInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\RuntimeDefinition;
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
		private ?CollectionInterface $rootCollection = null,
		private ?ScopeSet $rootScopes = null,
	) {
		if ($rootCollection !== null) {
			RuntimeDefinition::assertBuilt($rootCollection, self::class);
		}
		if (($rootCollection === null) !== ($rootScopes === null)) {
			throw new InvalidArgumentException('Root collection and root ScopeSet must both be provided or both omitted.');
		}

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

	public function getRootCollection(): ?CollectionInterface
	{
		return $this->rootCollection;
	}

	public function getRootScopes(): ?ScopeSet
	{
		return $this->rootScopes;
	}

	public function withRootScopes(CollectionInterface $collection, ScopeSet $rootScopes): self
	{
		RuntimeDefinition::assertBuilt($collection, 'ScopeContext::withRootScopes()');

		return new self($this->scopes, $this->excluded, $collection, $rootScopes);
	}

	public function forNested(): self
	{
		if ($this->rootScopes === null) {
			return $this;
		}

		return new self($this->scopes, $this->excluded);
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
		return $this->scopes->isEmpty()
			&& ($this->rootScopes === null || $this->rootScopes->isEmpty())
			&& $this->excluded === [];
	}

	public function without(BackedEnum|string ...$patterns): self
	{
		if ($patterns === []) {
			throw new InvalidArgumentException('At least one scope pattern is required.');
		}

		return new self(
			$this->scopes,
			array_merge($this->excluded, $patterns),
			$this->rootCollection,
			$this->rootScopes,
		);
	}

	public function mergeWith(self $child, bool $preserveRoot = false): self
	{
		if (! $this->scopes->isEmpty() && ! $child->scopes->isEmpty() && $this->scopes !== $child->scopes) {
			throw new InvalidArgumentException('Cannot embed a query with a conflicting ScopeSet inside another scoped query.');
		}

		$scopes = ! $this->scopes->isEmpty() ? $this->scopes : $child->scopes;
		$excluded = array_merge($this->excluded, $child->excluded);

		if (! $preserveRoot) {
			return new self($scopes, $excluded);
		}

		if (
			$this->rootScopes !== null
			&& $child->rootScopes !== null
			&& ($this->rootCollection !== $child->rootCollection || $this->rootScopes !== $child->rootScopes)
		) {
			throw new InvalidArgumentException('Cannot embed a query with a conflicting root ScopeSet inside another scoped query.');
		}

		$rootCollection = $child->rootCollection ?? $this->rootCollection;
		$rootScopes = $child->rootScopes ?? $this->rootScopes;

		return new self($scopes, $excluded, $rootCollection, $rootScopes);
	}

	/**
	 * @return list<Scope>
	 */
	public function activeFor(CollectionInterface $collection): array
	{
		return $this->filterExcluded($this->scopes->forCollection($collection));
	}

	/**
	 * @return list<Scope>
	 */
	public function activeForRoot(CollectionInterface $collection): array
	{
		if ($this->rootScopes !== null && $collection === $this->rootCollection) {
			return $this->filterExcluded($this->rootScopes->forCollection($collection));
		}

		return $this->activeFor($collection);
	}

	/**
	 * @return list<Scope>
	 */
	public function activeForSource(SelectQuery|Join $source): array
	{
		if ($source instanceof SelectQuery) {
			if ($source->isDerivedSource()) {
				return [];
			}

			return $this->activeForRoot($source->getCollection());
		}

		return $this->activeFor($source->getCollection());
	}

	public function usesRootScopesFor(SelectQuery|Join $source): bool
	{
		return $source instanceof SelectQuery
			&& ! $source->isDerivedSource()
			&& $this->rootScopes !== null
			&& $source->getCollection() === $this->rootCollection;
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

		foreach ($this->activeForSource($source) as $scope) {
			$list->add($scope->condition($source), $scope->name);
		}

		return $list;
	}

	/**
	 * @param list<Scope> $scopes
	 * @return list<Scope>
	 */
	private function filterExcluded(array $scopes): array
	{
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
