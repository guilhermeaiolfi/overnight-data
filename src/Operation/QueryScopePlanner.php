<?php

declare(strict_types=1);

namespace ON\Data\Operation;

use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;

/**
 * Plans source-aware {@see ScopeContext}s for reads and writes across root, nested,
 * self-referencing, and membership collections.
 */
final readonly class QueryScopePlanner
{
	public function __construct(
		private BehaviorResolver $behaviors,
		private PolicyResolver $policies,
	) {
	}

	/**
	 * Plan a source-aware {@see ScopeContext} for all collections participating in an operation.
	 *
	 * When an {@see OperationContext} is supplied:
	 * - Root scopes for `$context->collection` combine `$base`, behavior `operationScope()`, and policy `scope()`.
	 * - Nested scopes for every participating collection (including `$context->collection` when referenced
	 *   as a self-relation in selections, joins, or correlated EXISTS filters) combine `$base`, behavior
	 *   `scope()`, and policy `scope()`.
	 *
	 * Keeping root and nested scopes in separate {@see ScopeSet}s preserves distinct predicates that share
	 * the same scope name (even for standard CRUD permissions) while keeping base, required, and
	 * membership-restricting scopes intact on both sides.
	 *
	 * @param iterable<CollectionInterface> $collections
	 */
	public function plan(
		ScopeSet|ScopeContext $base,
		iterable $collections,
		mixed $user,
		?OperationContext $context = null,
		bool $includePolicies = true,
	): ScopeContext {
		$baseContext = $base instanceof ScopeContext ? $base : ScopeContext::fromSet($base);
		$baseScopes = $baseContext->getScopes();
		$excluded = $baseContext->getExcludedPatterns();

		$user = $context !== null ? $context->user : $user;
		$allCollections = [];
		foreach ($collections as $collection) {
			$allCollections[spl_object_id($collection)] = $collection;
		}
		if ($context !== null) {
			$allCollections[spl_object_id($context->collection)] = $context->collection;
		}

		$nestedScopes = $baseScopes;
		foreach ($allCollections as $collection) {
			$nestedScopes = $this->applyCollectionScopes(
				$nestedScopes,
				$excluded,
				$collection,
				$user,
				$context,
				$includePolicies,
				forRoot: false,
			);
		}

		if ($context === null) {
			return new ScopeContext($nestedScopes, $excluded);
		}

		$baseRootScopes = $baseContext->getRootCollection() === $context->collection
			&& $baseContext->getRootScopes() !== null
			? $baseContext->getRootScopes()
			: $baseScopes;

		$rootScopes = $this->applyCollectionScopes(
			$baseRootScopes,
			$excluded,
			$context->collection,
			$user,
			$context,
			$includePolicies,
			forRoot: true,
		);

		return (new ScopeContext($nestedScopes, $excluded))->withRootScopes($context->collection, $rootScopes);
	}

	/**
	 * Loaders can introduce new sources after the caller's query has been inspected.
	 * Keep these nested scopes local to the current read, including its user and behavior handlers.
	 * @param array<int, CollectionInterface> $collections
	 */
	public function planRead(ScopeContext $base, array $collections, OperationContext $context, bool $includePolicies): ScopeContext
	{
		$planned = $this->plan($base, $collections, $context->user, $context, $includePolicies);
		$excluded = $planned->getExcludedPatterns();
		$nested = $planned->getScopes();
		$scopes = ScopeSet::lazy(function (CollectionInterface $target) use ($collections, $nested, $excluded, $context, $includePolicies): array {
			if (isset($collections[spl_object_id($target)])) {
				return $nested->forCollection($target);
			}

			return $this->applyCollectionScopes(
				$nested,
				$excluded,
				$target,
				$context->user,
				$context,
				$includePolicies,
				forRoot: false,
			)->forCollection($target);
		});

		return new ScopeContext($scopes, $excluded, $context->collection, $planned->getRootScopes());
	}

	/**
	 * @param list<string> $excluded
	 */
	private function applyCollectionScopes(
		ScopeSet $scopes,
		array $excluded,
		CollectionInterface $collection,
		mixed $user,
		?OperationContext $context,
		bool $includePolicies,
		bool $forRoot,
	): ScopeSet {
		foreach ($this->behaviors->forRegistry($collection->getRegistry(), $context) as [$handler, $options]) {
			$scopeContext = new ScopeContext($scopes, $excluded);
			$scope = $forRoot && $context !== null
				? $handler->operationScope($context, $scopeContext, $options)
				: $handler->scope($collection, $user, $scopeContext, $options);
			if ($scope !== null) {
				$scopes = $scopes->with($collection, $this->tag('scope', $scope));
			}
		}

		foreach ($this->behaviors->forCollection($collection, $context) as [$handler, $options]) {
			$scopeContext = new ScopeContext($scopes, $excluded);
			$scope = $forRoot && $context !== null
				? $handler->operationScope($context, $scopeContext, $options)
				: $handler->scope($user, $scopeContext, $options);
			if ($scope !== null) {
				$scopes = $scopes->with($collection, $this->tag('scope', $scope));
			}
		}

		if ($includePolicies) {
			$scope = $this->policies->forCollection($collection)?->scope($user, new ScopeContext($scopes, $excluded));
			if ($scope !== null) {
				$scopes = $scopes->with($collection, $this->tag('policy', $scope));
			}
		}

		return $scopes;
	}

	private function tag(string $prefix, Scope $scope): Scope
	{
		return new Scope(
			str_starts_with($scope->name, $prefix . '.') ? $scope->name : $prefix . '.' . $scope->name,
			$scope->condition(...),
			$prefix === 'policy' || $scope->required,
			$scope->restrictsMembership,
		);
	}
}
