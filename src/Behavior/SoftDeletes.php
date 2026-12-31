<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\HooksInterface;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Support\FieldValues;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Data\Support\ServiceResolverInterface;
use UnitEnum;
use WeakMap;

/**
 * Turns ordinary deletes into `deleted_at` soft-deletes, scopes live rows by default,
 * and exposes explicit {@see SoftDeletePermission} operations for trash inspection,
 * restoration, and permanent deletion.
 */
final class SoftDeletes extends Behavior implements WriteBehaviorInterface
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

	public function register(HooksInterface $hooks, CollectionInterface $collection, array $options, mixed $user, DataRuntime $runtime): void
	{
		$field = self::getField($options);
		$gateway = $runtime->getGateway();
		$deletions = new WeakMap();
		$hooks->on(PlanHook::Plan, function (ChangeSet $change, Planning $planning) use ($field, $user, $gateway, $deletions): void {
			if ($change->values->has($field) || ($change->permission instanceof SoftDeletePermission && ! $change->values->isEmpty())) {
				throw AccessDeniedException::forUser($user);
			}
			if ($change->permission === SoftDeletePermission::Restore) {
				$command = Command::fromChangeSet($change);
				$command->values->set($field, null, Origin::Behavior);
			} elseif ($change->operation === ChangeOperation::Delete && $change->permission !== SoftDeletePermission::ForceDelete) {
				$command = Command::fromChangeSet($change, ChangeOperation::Update);
				$stamp = FieldValues::fromPhp($change->getCollection(), [$field => $this->clock->now()], $gateway);
				$command->values->set($stamp, origin: Origin::Behavior);
				$deletions[$command] = $stamp[$field];
			} else {
				return;
			}
			$planning->replacePrimaryCommand($change, $command);
		});

		$guard = static function (Command $command) use ($field, $user, $deletions): void {
			$valid = match (true) {
				$command->permission === SoftDeletePermission::ForceDelete =>
					$command->kind === ChangeOperation::Delete && $command->values->isEmpty(),
				$command->permission === SoftDeletePermission::Restore =>
					$command->kind === ChangeOperation::Update && $command->values->has($field) && $command->values->get($field) === null,
				$command->logicalOperation === ChangeOperation::Delete =>
					isset($deletions[$command]) && $command->values->get($field) === $deletions[$command],
				default => $command->kind !== ChangeOperation::Delete && ! $command->values->has($field),
			};
			if (! $valid) {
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

	private static function getField(array $options): string
	{
		return $options['field'] ?? 'deleted_at';
	}

	public static function define(Collection $collection, array $options, ServiceResolverInterface $services): void
	{
		$collection->field(self::getField($options), 'datetime')->nullable(true);
	}

	public function scope(mixed $user, ScopeContext $scope, array $options): Scope
	{
		return new Scope('live', static fn (FieldSourceInterface $row) => x()->isNull($row->field(self::getField($options))), required: true);
	}

	public function operationScope(OperationContext $context, ScopeContext $scope, array $options): Scope
	{
		if ($context->checkingWriteResult && $context->permission === SoftDeletePermission::Restore) {
			return $this->scope($context->user, $scope, $options);
		}
		if ($context->permission instanceof SoftDeletePermission
			|| ($context->checkingWriteResult && $context->permission === Action::Delete)
		) {
			return new Scope('trashed', static fn (FieldSourceInterface $row) => x()->isNotNull($row->field(self::getField($options))), required: true);
		}

		return $this->scope($context->user, $scope, $options);
	}
}
