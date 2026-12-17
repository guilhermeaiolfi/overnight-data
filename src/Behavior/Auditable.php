<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use InvalidArgumentException;
use LogicException;
use ON\Data\DataRuntimeProvider;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Record\ValueRef;
use Throwable;

/**
 * Records write audit entries in a hidden `audit_logs` collection, either strictly
 * inside the same flush transaction (`failSilently: false`) or best-effort after commit
 * (`failSilently: true`, the default).
 */
final class Auditable extends Behavior
{
	public const string LOG_COLLECTION = 'audit_logs';

	public function __construct(
		private readonly DataRuntimeProvider $runtime,
		private readonly ActorId $actors,
		private readonly Clock $clock,
	) {
	}

	public function define(Collection $collection, array $options): void
	{
		if (! is_bool($options['failSilently'] ?? true)) {
			throw new InvalidArgumentException('Auditable failSilently must be a boolean.');
		}
		if ($collection->getName() === self::LOG_COLLECTION) {
			throw new InvalidArgumentException('The audit log cannot audit itself.');
		}

		$definitions = $collection->getDefinitions();
		if (! $definitions->hasCollection(self::LOG_COLLECTION)) {
			$definitions->collection(self::LOG_COLLECTION)->hidden(true)->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('collection', 'string')->end()
				->field('record_id', 'text')->nullable(true)->end()
				->field('action', 'string')->end()
				->field('actor_id', 'string')->nullable(true)->end()
				->field('created_at', 'datetime')->end();
		}
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		if ($options['failSilently'] ?? true) {
			return;
		}

		$effect = $draft->get($id);
		$collection = $effect->collection;
		$logCollection = $collection->getRegistry()->getCollection(self::LOG_COLLECTION);
		if ($logCollection === null) {
			throw new LogicException(sprintf("Audit log collection '%s' is not registered.", self::LOG_COLLECTION));
		}

		$identity = $effect->record?->getKey()?->getValues() ?? $effect->uniqueIdentity;
		if ($effect->record !== null && $effect->operation === RowEffectOperation::Insert && $collection->hasPrimaryKey()) {
			foreach ($collection->getPrimaryKey() as $field) {
				$identity[$field] = $effect->values[$field] ?? $effect->record->getValueRef($field);
			}
		}

		$draft->append(RowEffect::insert(
			$logCollection,
			$this->entry($effect, $identity, $context),
			after: [$id],
		));
	}

	public function afterCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
		if (! ($options['failSilently'] ?? true)) {
			return;
		}

		try {
			$logCollection = $write->collection->getRegistry()->getCollection(self::LOG_COLLECTION);
			if ($logCollection === null) {
				return;
			}

			$this->runtime->get()->getCommandExecutor()->execute(new InsertCommand(
				$logCollection,
				$this->entry($write, $write->identity !== [] ? $write->identity : $write->uniqueIdentity, $context),
			));
		} catch (Throwable) {
			// The application write has committed. A failed optional log must not invite a retry.
		}
	}

	/**
	 * @param array<string, mixed> $identity
	 * @return array<string, mixed>
	 */
	private function entry(RowEffect|ExecutedWrite $write, array $identity, OperationContext $context): array
	{
		$action = $write->removesRecord ? 'delete' : $write->operation->value;
		$isRootTarget = $write->collection === $context->collection
			&& ($context->key === null || ($write->record?->getKey()?->equals($context->key) ?? false));
		if ($isRootTarget && $context->permission !== $context->operation) {
			$action = $context->permission->name;
		}

		return [
			'collection' => $write->collection->getName(),
			'record_id' => $this->recordId($identity),
			'action' => $action,
			'actor_id' => $this->actors->resolve($context->user),
			'created_at' => $this->clock->now(),
		];
	}

	/**
	 * @param array<string, mixed> $identity
	 */
	private function recordId(array $identity): mixed
	{
		if (count($identity) <= 1) {
			// A scalar ValueRef is resolved by the ORM after the source insert.
			return array_values($identity)[0] ?? null;
		}

		foreach ($identity as $field => $value) {
			if ($value instanceof ValueRef) {
				if (! $value->isResolved()) {
					throw new InvalidArgumentException('Strict auditing requires composite keys to be known before execution.');
				}
				$identity[$field] = $value->resolve();
			}
		}

		return json_encode($identity, JSON_THROW_ON_ERROR);
	}
}
