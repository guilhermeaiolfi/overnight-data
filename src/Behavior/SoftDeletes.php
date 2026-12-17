<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use Closure;
use ON\Data\Definition\Collection\Collection;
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
use function ON\Data\Query\x;
use ON\Data\Repository\RepositoryManager;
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

	/**
	 * @param array<int|string, mixed> $fields
	 * @return list<array<string, mixed>>
	 */
	public static function trashed(
		RepositoryManager $repositories,
		string $collection,
		array $fields = ['*'],
		mixed $user = null,
	): array {
		$result = $repositories->perform($collection, SoftDeletePermission::ViewTrashed, $user, fields: $fields);
		assert(is_array($result));

		/** @var list<array<string, mixed>> $result */
		return $result;
	}

	/**
	 * @param Key|array<array-key, mixed>|int|string $key
	 */
	public static function restore(
		RepositoryManager $repositories,
		string $collection,
		Key|array|int|string $key,
		mixed $user = null,
	): FlushResult {
		$result = $repositories->perform($collection, SoftDeletePermission::Restore, $user, key: $key);
		assert($result instanceof FlushResult);

		return $result;
	}

	/**
	 * @param Key|array<array-key, mixed>|int|string $key
	 */
	public static function forceDelete(
		RepositoryManager $repositories,
		string $collection,
		Key|array|int|string $key,
		mixed $user = null,
	): FlushResult {
		$result = $repositories->perform($collection, SoftDeletePermission::ForceDelete, $user, key: $key);
		assert($result instanceof FlushResult);

		return $result;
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
