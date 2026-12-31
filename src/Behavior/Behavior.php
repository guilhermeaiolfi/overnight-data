<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use Closure;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use UnitEnum;

/**
 * Collection-scoped behavior participating in schema definition, query scoping,
 * and read middleware. Implement WriteBehaviorInterface to register persistence hooks.
 *
 * Avoid storing mutable per-operation state on shared handler instances; keep state on
 * the stack or bind a transient factory in your service resolver.
 */
abstract class Behavior extends BehaviorDefinition
{
	/**
	 * Supply a separate definition when the handler needs runtime-only services.
	 * @return class-string<BehaviorDefinition>
	 */
	public static function getDefinitionClass(): string
	{
		return static::class;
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
