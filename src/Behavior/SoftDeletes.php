<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Behavior\SoftDeletesBehavior;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\Hooks;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use UnitEnum;

/**
 * Turns ordinary deletes into `deleted_at` soft-deletes, scopes live rows by default,
 * and exposes explicit {@see SoftDeletePermission} operations for trash inspection,
 * restoration, and permanent deletion.
 */
final class SoftDeletes extends Behavior implements WriteBehavior
{
	public function __construct(private readonly Clock $clock)
	{
	}

	public static function trashed(
		DataRuntime $runtime,
		CollectionInterface $collection,
	): SelectQuery {
		return $runtime->query($collection, permission: SoftDeletePermission::ViewTrashed);
	}

	/** @param Key|array<string, mixed>|int|string $key */
	public static function restore(
		DataRuntime $runtime,
		CollectionInterface $collection,
		Key|array|int|string $key,
	): bool {
		$session = $runtime->session();
		$session->perform($collection, SoftDeletePermission::Restore, $key);

		return $session->flush();
	}

	/** @param Key|array<string, mixed>|int|string $key */
	public static function forceDelete(
		DataRuntime $runtime,
		CollectionInterface $collection,
		Key|array|int|string $key,
	): bool {
		$session = $runtime->session();
		$session->perform($collection, SoftDeletePermission::ForceDelete, $key);

		return $session->flush();
	}

	public function register(Hooks $hooks, CollectionInterface $collection, array $options, mixed $user, DataRuntime $runtime): void
	{
		$strategy = new SoftDeletesBehavior(clock: $this->clock->now(...), hardDeletePermission: SoftDeletePermission::ForceDelete);
		$strategy->register($hooks);

		$column = $collection->getField('deleted_at')->getColumn();
		$hooks->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning) use ($column, $user): void {
			if ($change->permission instanceof SoftDeletePermission && ! $change->values->isEmpty()) {
				throw AccessDeniedException::forUser($user);
			}
			if ($change->permission === SoftDeletePermission::Restore) {
				$restore = Command::fromChangeSet($change);
				$restore->values->set($column, null, Origin::Behavior);
				$planning->replacePrimaryCommand($change, $restore);
			} elseif ($change->values->has($column) || $change->values->has('deleted_at')) {
				throw AccessDeniedException::forUser($user);
			}
		});
		$guard = static function (Command $command) use ($column, $user, $strategy): void {
			if ($command->permission === SoftDeletePermission::ForceDelete) {
				if ($command->kind !== ChangeOperation::Delete || ! $command->values->isEmpty()) {
					throw AccessDeniedException::forUser($user);
				}

				return;
			}
			if ($command->kind === ChangeOperation::Delete) {
				throw AccessDeniedException::forUser($user);
			}
			if ($command->permission === SoftDeletePermission::Restore) {
				if ($command->kind !== ChangeOperation::Update || ! $command->values->has($column) || $command->values->get($column) !== null) {
					throw AccessDeniedException::forUser($user);
				}

				return;
			}
			if ($strategy->isSoftDelete($command, $column)) {
				return;
			}
			if ($command->values->has($column) || $command->values->has('deleted_at') || ($command->logicalOperation === ChangeOperation::Delete && $command->kind === ChangeOperation::Update)) {
				throw AccessDeniedException::forUser($user);
			}
		};
		$hooks->on(CommandHook::Enrich, $guard);
		$hooks->on(CommandHook::BeforeExecute, $guard);
	}

	public function operationFor(UnitEnum $permission, array $options): ?Action
	{
		return match ($permission) {
			SoftDeletePermission::ViewTrashed => Action::List,
			SoftDeletePermission::Restore => Action::Update,
			SoftDeletePermission::ForceDelete => Action::Delete,
			default => null,
		};
	}

	public function define(Collection $collection, array $options): void
	{
		$collection->field('deleted_at', 'datetime')->nullable(true);
	}

	public function scope(mixed $user, ScopeContext $scope, array $options): Scope
	{
		return new Scope('live', static fn (FieldSourceInterface $row) => x()->isNull($row->field('deleted_at')), required: true);
	}

	public function operationScope(OperationContext $context, ScopeContext $scope, array $options): Scope
	{
		if ($context->checkingWriteResult && $context->permission === SoftDeletePermission::Restore) {
			return $this->scope($context->user, $scope, $options);
		}
		if ($context->permission instanceof SoftDeletePermission
			|| ($context->checkingWriteResult && $context->permission === Action::Delete)
		) {
			return new Scope('trashed', static fn (FieldSourceInterface $row) => x()->isNotNull($row->field('deleted_at')), required: true);
		}

		return $this->scope($context->user, $scope, $options);
	}
}
