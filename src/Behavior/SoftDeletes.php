<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Hook\HookScope;
use ON\Data\Key;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationHook;
use ON\Data\Operation\Scoping;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\FlushScope;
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
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use UnitEnum;

/**
 * Turns ordinary deletes into `deleted_at` soft-deletes, scopes live rows by default,
 * and exposes explicit {@see SoftDeletePermission} operations for trash inspection,
 * restoration, and permanent deletion.
 */
final class SoftDeletes extends Behavior
{
	use AppliesToCollections;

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

	#[On(PlanHook::Plan)]
	public function plan(ChangeSet $change, Planning $planning): void
	{
		$field = self::getField($planning->getOptions());
		$user = $planning->getUser();
		if ($change->values->has($field) || ($change->permission instanceof SoftDeletePermission && ! $change->values->isEmpty())) {
			throw AccessDeniedException::forUser($user);
		}
		if ($change->permission === SoftDeletePermission::Restore) {
			$command = Command::fromChangeSet($change);
			$command->values->set($field, null, Origin::Behavior);
		} elseif ($change->operation === ChangeOperation::Delete && $change->permission !== SoftDeletePermission::ForceDelete) {
			$command = Command::fromChangeSet($change, ChangeOperation::Update);
			$stamp = FieldValues::fromPhp($change->getCollection(), [$field => $this->clock->now()], $planning->getRuntime()->getGateway());
			$command->values->set($stamp, origin: Origin::Behavior);
			$planning->metadata(self::class, $stamp[$field], $command);
		} else {
			return;
		}
		$planning->replacePrimaryCommand($change, $command);
	}

	#[On(CommandHook::Enrich)]
	#[On(CommandHook::BeforeExecute)]
	public function guard(Command $command, FlushScope $scope): void
	{
		$field = self::getField($scope->getOptions());
		$user = $scope->getUser();
		$stamp = $scope->getMetadata(self::class, null, $command);
		$valid = match (true) {
			$command->permission === SoftDeletePermission::ForceDelete =>
				$command->kind === ChangeOperation::Delete && $command->values->isEmpty(),
			$command->permission === SoftDeletePermission::Restore =>
				$command->kind === ChangeOperation::Update && $command->values->has($field) && $command->values->get($field) === null,
			$command->logicalOperation === ChangeOperation::Delete =>
				isset($stamp) && $command->values->get($field) === $stamp,
			default => $command->kind !== ChangeOperation::Delete && ! $command->values->has($field),
		};
		if (! $valid) {
			throw AccessDeniedException::forUser($user);
		}
	}

	#[On(OperationHook::Permission)]
	public function action(UnitEnum $permission, HookScope $scope): ?Action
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

	private static function defineCollection(Collection $collection, array $options): void
	{
		$collection->field(self::getField($options), 'datetime')->nullable(true);
	}

	#[On(OperationHook::Scope)]
	public function filter(CollectionInterface $collection, Scoping $scope): Scope
	{
		$context = $scope->getOperation();
		$field = self::getField($scope->getOptions());
		$trashed = $context?->permission instanceof SoftDeletePermission;
		if ($context?->checkingWriteResult) {
			$trashed = $context->permission === Action::Delete || ($trashed && $context->permission !== SoftDeletePermission::Restore);
		}
		if ($trashed) {
			return new Scope('trashed', static fn (FieldSourceInterface $row) => x()->isNotNull($row->field($field)), required: true);
		}

		return new Scope('live', static fn (FieldSourceInterface $row) => x()->isNull($row->field($field)), required: true);
	}
}
