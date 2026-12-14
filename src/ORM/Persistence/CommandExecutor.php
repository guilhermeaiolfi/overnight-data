<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use Closure;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\RepresentationInterface;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\Transaction\TransactionLifecycleInterface;
use RuntimeException;

/**
 * Adapter-agnostic write boundary: projects concrete command values from canonical
 * PHP to storage before delegating to a backend command executor.
 */
final class CommandExecutor implements TransactionalCommandExecutorInterface, TransactionLifecycleInterface
{
	private readonly ConversionGateway $gateway;

	public function __construct(
		private readonly TransactionalCommandExecutorInterface $inner,
		?ConversionGateway $gateway = null,
	) {
		$this->gateway = $gateway ?? ConversionGateway::createDefault();
	}

	public function execute(CommandInterface $command): CommandResult
	{
		$result = $this->inner->execute($this->toStorageCommand($command));

		return $this->fromStorageResult($command->getCollection(), $result);
	}

	public function isInTransaction(): ?bool
	{
		return $this->inner->isInTransaction();
	}

	public function transactionDepth(): int
	{
		return $this->inner instanceof TransactionLifecycleInterface
			? $this->inner->transactionDepth()
			: 0;
	}

	public function onTransactionComplete(
		Closure $onCommit,
		?Closure $onRollback = null,
		?Closure $onIndeterminate = null,
	): void {
		if (! $this->inner instanceof TransactionLifecycleInterface) {
			throw new RuntimeException('Underlying command executor does not support transaction completion callbacks.');
		}

		$this->inner->onTransactionComplete($onCommit, $onRollback, $onIndeterminate);
	}

	public function transaction(callable $callback): mixed
	{
		return $this->inner->transaction($callback);
	}

	private function toStorageCommand(CommandInterface $command): CommandInterface
	{
		return match (true) {
			$command instanceof InsertCommand => new InsertCommand(
				$command->getCollection(),
				$this->convertValues($command->getCollection(), $command->getValues()),
				$command->getExpectedAffectedRows(),
			),
			$command instanceof UpdateCommand => new UpdateCommand(
				$command->getCollection(),
				$this->convertValues($command->getCollection(), $command->getIdentity()),
				$this->convertValues($command->getCollection(), $command->getChanges()),
				$command->getExpectedAffectedRows(),
				$command->getConditions(),
				$command->getFieldSource(),
			),
			$command instanceof DeleteCommand => new DeleteCommand(
				$command->getCollection(),
				$this->convertValues($command->getCollection(), $command->getIdentity()),
				$command->getExpectedAffectedRows(),
				$command->getConditions(),
				$command->getFieldSource(),
			),
			default => throw new InvalidCommandException(sprintf(
				"Unsupported persistence command '%s'.",
				$command::class,
			)),
		};
	}

	private function fromStorageResult(CollectionInterface $collection, CommandResult $result): CommandResult
	{
		$generated = $result->getGeneratedValues();
		if ($generated === []) {
			return $result;
		}

		return new CommandResult(
			$result->getAffectedRows(),
			$this->convertValues($collection, $generated, StorageRepresentation::class, PhpRepresentation::class),
		);
	}

	/**
	 * @param array<string, mixed> $values
	 * @param class-string<RepresentationInterface> $from
	 * @param class-string<RepresentationInterface> $to
	 * @return array<string, mixed>
	 */
	private function convertValues(
		CollectionInterface $collection,
		array $values,
		string $from = PhpRepresentation::class,
		string $to = StorageRepresentation::class,
	): array {
		$converted = [];
		foreach ($values as $fieldName => $value) {
			$field = $collection->getField((string) $fieldName) ?? throw new InvalidCommandException(sprintf(
				"Persistence command for collection '%s' contains unknown field '%s'.",
				$collection->getName(),
				$fieldName,
			));
			$converted[$field->getName()] = $this->gateway->to(
				$from,
				$value,
				$to,
				LeafNodeResolution::fromField($field),
			);
		}

		return $converted;
	}
}
