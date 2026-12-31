<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use Closure;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Support\ServiceResolverInterface;
use UnitEnum;

/**
 * Collection-scoped behavior participating in schema definition, query scoping,
 * and read middleware. Implement WriteBehaviorInterface to register persistence hooks.
 *
 * Avoid storing mutable per-operation state on shared handler instances; keep state on
 * the stack or bind a transient factory in your service resolver.
 */
abstract class Behavior
{
	/**
	 * Mutate the working collection schema during {@see Definitions::build()}
	 * before relation foreign-key generation.
	 *
	 * @param array<string, mixed> $options
	 */
	public static function define(Collection $collection, array $options, ServiceResolverInterface $services): void
	{
	}

	/**
	 * Validate or finalize behavior invariants on the working collection after
	 * relation foreign-key generation has populated derived fields.
	 *
	 * @param array<string, mixed> $options
	 */
	public static function validate(Collection $collection, array $options, ServiceResolverInterface $services): void
	{
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function scope(mixed $user, ScopeContext $scope, array $options): ?Scope
	{
		return null;
	}

	/**
	 * Translate a permission owned by this behavior into an ordinary CRUD action.
	 *
	 * @param array<string, mixed> $options
	 */
	public function operationFor(UnitEnum $permission, array $options): ?Action
	{
		return null;
	}

	/**
	 * @param Closure(): mixed $next
	 * @param array<string, mixed> $options
	 */
	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		return $next();
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function operationScope(OperationContext $context, ScopeContext $scope, array $options): ?Scope
	{
		return $this->scope($context->user, $scope, $options);
	}
}
