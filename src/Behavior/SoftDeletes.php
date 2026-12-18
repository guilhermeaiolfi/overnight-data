<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use Closure;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffectOperation;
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
final class SoftDeletes extends Behavior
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

	/**
	 * @param Key|array<array-key, mixed>|int|string $key
	 */
	public static function restore(
		DataRuntime $runtime,
		CollectionInterface $collection,
		Key|array|int|string $key,
	): FlushResult {
		$session = $runtime->session();
		$session->perform($collection, SoftDeletePermission::Restore, $key);

		return $session->flush();
	}

	/**
	 * @param Key|array<array-key, mixed>|int|string $key
	 */
	public static function forceDelete(
		DataRuntime $runtime,
		CollectionInterface $collection,
		Key|array|int|string $key,
	): FlushResult {
		$session = $runtime->session();
		$session->perform($collection, SoftDeletePermission::ForceDelete, $key);

		return $session->flush();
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
		return new Scope('live', static fn (FieldSourceInterface $row) => x()->isNull($row->field('deleted_at')));
	}

	public function operationScope(OperationContext $context, ScopeContext $scope, array $options): Scope
	{
		if ($context->permission instanceof SoftDeletePermission) {
			return new Scope('trashed', static fn (FieldSourceInterface $row) => x()->isNotNull($row->field('deleted_at')));
		}

		return $this->scope($context->user, $scope, $options);
	}

	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		if ($context->permission === SoftDeletePermission::Restore) {
			$context->data = ['deleted_at' => null];
		}

		return $next();
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$effect = $draft->get($id);
		$isRootTarget = $effect->collection === $context->collection
			&& ($context->key === null || ($effect->record?->getKey()?->equals($context->key) ?? false));
		$permission = $isRootTarget ? $context->permission : null;

		if ($effect->operation === RowEffectOperation::Delete) {
			if ($permission !== SoftDeletePermission::ForceDelete) {
				$draft->replace($id, $effect->toUpdate(['deleted_at' => $this->clock->now()], removesRecord: true));
			}

			return;
		}

		if (array_key_exists('deleted_at', $effect->values)) {
			if ($permission !== SoftDeletePermission::Restore || $effect->values['deleted_at'] !== null) {
				throw AccessDeniedException::forUser($context->user);
			}
		}
	}
}
