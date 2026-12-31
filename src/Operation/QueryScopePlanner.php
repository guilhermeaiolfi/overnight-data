<?php

declare(strict_types=1);

namespace ON\Data\Operation;

use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Hook\HookDispatcher;
use ON\Data\Hook\Metadata;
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
	 * - Root scopes for `$context->collection` combine `$base`, root behavior scopes, and policy `scope()`.
	 * - Nested scopes for every participating collection (including `$context->collection` when referenced
	 *   as a self-relation in selections, joins, or correlated EXISTS filters) combine `$base`, nested behavior scopes, and policy `scope()`.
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
		$metadata = $context?->metadata ?? new Metadata();
		foreach ($this->behaviors->handlers(OperationHook::Scope, $collection, $user) as [$handler, $binding]) {
			$scoping = new Scoping($metadata, new ScopeContext($scopes, $excluded), $forRoot ? $context : null);
			$scope = HookDispatcher::invoke($handler, $collection, $scoping, $binding);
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
