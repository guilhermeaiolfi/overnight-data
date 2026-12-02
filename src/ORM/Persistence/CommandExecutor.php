<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\Database\TransactionStateAwareInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\RepresentationInterface;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\ORM\Exception\InvalidCommandException;

/**
 * Adapter-agnostic write boundary: projects command values from canonical PHP
 * to storage before delegating to a backend command executor.
 *
 * Resolves references on the original command and converts a separate command for storage.
 */
final class CommandExecutor implements CommandExecutorInterface, TransactionalCommandExecutorInterface, TransactionStateAwareInterface
{
	private readonly ConversionGateway $gateway;

	private readonly CommandValueResolver $commandValueResolver;

	public function __construct(
		private readonly CommandExecutorInterface $inner,
		?ConversionGateway $gateway = null,
		?CommandValueResolver $commandValueResolver = null,
	) {
		$this->gateway = $gateway ?? ConversionGateway::createDefault();
		$this->commandValueResolver = $commandValueResolver ?? new CommandValueResolver();
	}

	public function execute(CommandInterface $command): CommandResult
	{
		$this->commandValueResolver->assertReady($command);

		$result = $this->inner->execute($this->toStorageCommand($command));

		return $this->fromStorageResult($command->getCollection(), $result);
	}

	public function isInTransaction(): ?bool
	{
		return $this->inner instanceof TransactionStateAwareInterface ? $this->inner->isInTransaction() : null;
	}

	public function transaction(callable $callback): mixed
	{
		if (! $this->inner instanceof TransactionalCommandExecutorInterface) {
			throw new InvalidCommandException(sprintf(
				"Cannot open a persistence transaction because inner executor '%s' does not implement %s.",
				$this->inner::class,
				TransactionalCommandExecutorInterface::class,
			));
		}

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
				$this->convertPreconditions($command->getCollection(), $command->getPreconditions()),
			),
			$command instanceof DeleteCommand => new DeleteCommand(
				$command->getCollection(),
				$this->convertValues($command->getCollection(), $command->getIdentity()),
				$command->getExpectedAffectedRows(),
				$this->convertPreconditions($command->getCollection(), $command->getPreconditions()),
			),
			default => throw new InvalidCommandException(sprintf(
				"Unsupported persistence command '%s'.",
				$command::class,
			)),
		};
	}

	/**
	 * @param list<RowPreconditionInterface> $preconditions
	 * @return list<RowPreconditionInterface>
	 */
	private function convertPreconditions(CollectionInterface $targetCollection, array $preconditions): array
	{
		$converted = [];
		foreach ($preconditions as $precondition) {
			if ($precondition instanceof FieldMatchPrecondition) {
				/** @var non-empty-array<string, mixed> $fields */
				$fields = $this->convertValues($targetCollection, $precondition->fields);
				$converted[] = new FieldMatchPrecondition($fields);

				continue;
			}

			if ($precondition instanceof RelatedRowPrecondition) {
				/** @var non-empty-array<string, mixed> $identity */
				$identity = $this->convertValues($precondition->collection, $precondition->identity);
				$converted[] = new RelatedRowPrecondition(
					$precondition->collection,
					$identity,
					$precondition->keys,
				);

				continue;
			}

			throw new InvalidCommandException(sprintf(
				"Unsupported row precondition '%s'.",
				$precondition::class,
			));
		}

		return $converted;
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
