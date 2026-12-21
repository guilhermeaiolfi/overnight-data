<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use Closure;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushPlan;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Session;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use Throwable;
use UnitEnum;

/**
 * Registry-wide behavior participating in schema definition, query scoping,
 * operation middleware, and flush persistence hooks across all collections.
 */
abstract class RegistryBehavior
{
	/**
	 * Mutate the working definitions graph during {@see Definitions::build()}
	 * before collection behaviors and relation foreign-key generation.
	 *
	 * @param array<string, mixed> $options
	 */
	public function define(Definitions $definitions, array $options): void
	{
	}

	/**
	 * Runs on the working definitions graph after collection behaviors,
	 * relation foreign-key generation, and behavior validation have completed.
	 *
	 * @param array<string, mixed> $options
	 */
	public function afterDefine(Definitions $definitions, array $options): void
	{
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function scope(CollectionInterface $collection, mixed $user, ScopeContext $scope, array $options): ?Scope
	{
		return null;
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function operationScope(OperationContext $context, ScopeContext $scope, array $options): ?Scope
	{
		return $this->scope($context->collection, $context->user, $scope, $options);
	}

	/**
	 * Translate a permission owned by this behavior into an ordinary CRUD action.
	 *
	 * @param array<string, mixed> $options
	 */
	public function operationFor(CollectionInterface $collection, UnitEnum $permission, array $options): ?Action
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
	public function beforeFlush(Session $session, OperationContext $context, array $options): void
	{
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function planOperation(FlushPlan $plan, RecordSnapshot $record, OperationContext $context, array $options): void
	{
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function transform(FlushPlan $plan, int $id, OperationContext $context, array $options): void
	{
	}

	/**
	 * Validate an applied write after generated keys resolve. Throw to roll back the transaction.
	 *
	 * @param array<string, mixed> $options
	 */
	public function beforeCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function afterCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function afterFlushCommit(FlushResult $result, OperationContext $context, array $options): void
	{
	}

	/**
	 * @param array<string, mixed> $options
	 */
	public function afterFlushRollback(Throwable $exception, OperationContext $context, array $options): void
	{
	}
}
