<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use Closure;
use ON\Data\Definition\Collection\Collection;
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
 * Collection-scoped behavior participating in schema definition, query scoping,
 * operation middleware, and flush persistence hooks.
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
	public function define(Collection $collection, array $options): void
	{
	}

	/**
	 * Validate or finalize behavior invariants on the working collection after
	 * relation foreign-key generation has populated derived fields.
	 *
	 * @param array<string, mixed> $options
	 */
	public function validate(Collection $collection, array $options): void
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

	/**
	 * Runs once per participating behavior right before Session::flush(), after staged changes are synced.
	 *
	 * @param array<string, array<string, mixed>> $registrations
	 */
	public function beforeFlush(Session $session, OperationContext $context, array $registrations): void
	{
	}

	/**
	 * Observe a logical record operation during planning—even when it produced no own-row write
	 * (such as an M2M relation change)—and optionally contribute writes to the plan.
	 *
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
	 * Runs once per participating behavior immediately after a flush commits, receiving all executed writes
	 * and each participating collection's behavior options (keyed by collection name).
	 *
	 * @param array<string, array<string, mixed>> $registrations
	 */
	public function afterFlushCommit(FlushResult $result, OperationContext $context, array $registrations): void
	{
	}

	/**
	 * Runs once per participating behavior in reverse order when a flush fails or rolls back.
	 *
	 * @param array<string, array<string, mixed>> $registrations
	 */
	public function afterFlushRollback(Throwable $exception, OperationContext $context, array $registrations): void
	{
	}
}
