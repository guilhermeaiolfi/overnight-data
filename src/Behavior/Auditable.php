<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use InvalidArgumentException;
use LogicException;
use ON\Data\Database\StorageValues;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Hook\HookScope;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\BeforeCommit;
use ON\Data\ORM\Hook\BeforeExecution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Support\FieldValues;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Database\Query\Write\PersistenceCommand;
use RuntimeException;
use Throwable;

/**
 * Records write audit entries in a hidden `audit_logs` collection, either strictly
 * inside the same flush transaction (`failSilently: false`) or best-effort after commit
 * (`failSilently: true`, the default).
 */
final class Auditable extends Behavior
{
	use AppliesToCollections;

	public const string LOG_COLLECTION = 'audit_logs';

	public function __construct(
		private readonly ActorId $actors,
		private readonly Clock $clock,
	) {
	}

	private static function defineCollection(Collection $collection, array $options): void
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

	#[On(CommandHook::BeforeExecute)]
	public function checkKey(Command $command, BeforeExecution $scope): void
	{
		$collection = $command->getCollection();
		if (($scope->getOptions()['failSilently'] ?? true) || $command->kind !== ChangeOperation::Create
			|| ! $collection->hasPrimaryKey() || count($collection->getPrimaryKey()) < 2) {
			return;
		}
		foreach ($collection->getPrimaryKeyFields() as $field) {
			if ($field->isAutoIncrement() && ! isset($command->values->getAll()[$field->getName()])) {
				throw new InvalidArgumentException('Strict auditing requires composite keys to be known before execution.');
			}
		}
	}

	/** @param list<Outcome> $outcomes */
	#[On(ReportHook::BeforeCommit)]
	public function beforeCommit(array $outcomes, BeforeCommit $scope): void
	{
		if (! ($scope->getOptions()['failSilently'] ?? true)) {
			$this->audit($outcomes, $scope, optional: false);
		}
	}

	/** @param list<Outcome> $outcomes */
	#[On(ReportHook::Committed)]
	public function committed(array $outcomes, HookScope $scope): void
	{
		if ($scope->getOptions()['failSilently'] ?? true) {
			$this->audit($outcomes, $scope, optional: true);
		}
	}

	/** @param list<Outcome> $outcomes */
	private function audit(array $outcomes, HookScope $scope, bool $optional): void
	{
		$collection = $scope->getCollection();
		$user = $scope->getUser();
		$runtime = $scope->getRuntime();
		$identities = [];
		foreach ($outcomes as $outcome) {
			$command = $outcome->command;
			if ($command->getCollection() !== $collection || $outcome->affectedRows === 0) {
				continue;
			}

			try {
				$record = $command->getRecord();
				$identity = [];
				if ($record !== null) {
					$id = $record->getIdentity();
					$identity = $this->outcomeIdentity($outcome, $identities[$id] ?? []);
					$identities[$id] = $identity;
				}
				$action = $command->permission?->name ?? match ($command->logicalOperation) {
					ChangeOperation::Create => 'insert',
					ChangeOperation::Update => 'update',
					ChangeOperation::Delete => 'delete',
				};
				$this->append($collection, FieldValues::toPhp($collection, $identity, $runtime->getGateway()), $action, $user, $runtime);
			} catch (Throwable $error) {
				if (! $optional) {
					throw $error;
				}
			}
		}
	}

	/**
	 * @param array<string, mixed> $prior
	 * @return array<string, mixed>
	 */
	private function outcomeIdentity(Outcome $outcome, array $prior): array
	{
		$collection = $outcome->command->getCollection();
		if (! $collection->hasPrimaryKey()) {
			return [];
		}

		$values = ($outcome->generatedKey?->getValues() ?? [])
			+ ($outcome->getFirstRow() ?? [])
			+ $prior
			+ ($outcome->command->getRecord()?->getKey()?->getValues() ?? []);
		$identity = [];
		foreach ($collection->getPrimaryKeyFields() as $field) {
			$value = $values[$field->getName()] ?? null;
			if ($value === null) {
				return [];
			}
			$identity[$field->getName()] = $value;
		}

		return $identity;
	}

	/** @param array<string, mixed> $identity */
	private function append(CollectionInterface $collection, array $identity, string $action, mixed $user, DataRuntime $runtime): void
	{
		$log = $collection->getRegistry()->getCollection(self::LOG_COLLECTION)
			?? throw new LogicException(sprintf("Audit log collection '%s' is not registered.", self::LOG_COLLECTION));
		$columns = [];
		foreach ($this->entryValues($collection->getName(), $identity, $action, $user) as $name => $value) {
			$field = $log->getField($name)
				?? throw new LogicException(sprintf("Audit log collection lacks field '%s'.", $name));
			$columns[$field->getName()] = $value;
		}
		$storage = new StorageValues($runtime->getGateway());
		$result = $runtime->database()->execute(PersistenceCommand::insert($log->getTable(), $storage->encode($log, FieldValues::fromPhp($log, $columns, $runtime->getGateway()))));
		if ($result->affectedRows !== 1) {
			throw new RuntimeException(sprintf("Audit insert on '%s' must write exactly one row.", $log->getName()));
		}
	}

	/**
	 * @param array<string, mixed> $identity
	 * @return array<string, mixed>
	 */
	private function entryValues(string $collection, array $identity, string $action, mixed $user): array
	{
		return [
			'collection' => $collection,
			'record_id' => $this->recordId($identity),
			'action' => $action,
			'actor_id' => $this->actors->resolve($user),
			'created_at' => $this->clock->now(),
		];
	}

	/**
	 * @param array<string, mixed> $identity
	 */
	private function recordId(array $identity): mixed
	{
		if (count($identity) <= 1) {
			return array_values($identity)[0] ?? null;
		}

		return json_encode($identity, JSON_THROW_ON_ERROR);
	}
}
