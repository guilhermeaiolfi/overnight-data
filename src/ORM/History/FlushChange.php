<?php

declare(strict_types=1);

namespace ON\Data\ORM\History;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\CommandResult;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\Internal\RowCommand;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\ORM\Record\RecordSnapshot;

final readonly class FlushChange
{
	/**
	 * @internal Constructed from detached snapshots by the flush scheduler.
	 * @param array<string, mixed> $identity
	 * @param array<string, mixed> $before
	 * @param array<string, mixed> $after
	 * @param list<string> $changedFields
	 * @param array<string, list<string>> $unavailableFields
	 */
	public function __construct(
		private CollectionInterface $collection,
		public FlushChangeOperation $operation,
		public FlushChangeSource $source,
		public string $commandType,
		public int $affectedRows,
		public array $identity,
		public array $before,
		public array $after,
		public array $changedFields,
		public array $unavailableFields,
		public ?string $irreversibleReason,
	) {
	}

	/** @internal */
	public static function fromExecutedWrite(ExecutedWrite $write): self
	{
		return self::fromCommand($write->command, $write->result, $write->record);
	}

	/** @internal */
	public static function fromCommand(
		CommandInterface $command,
		CommandResult $result,
		?RecordSnapshot $record = null,
	): self {
		$collection = $command->getCollection();
		$source = $record === null ? FlushChangeSource::Extra : FlushChangeSource::Record;
		$original = $record?->getOriginalValues() ?? [];
		$identity = $before = $after = [];

		if ($command instanceof InsertCommand) {
			$operation = FlushChangeOperation::Insert;
			$after = array_replace($command->getValues(), $result->getGeneratedValues());
			$identity = $collection->hasPrimaryKey()
				? array_intersect_key($after, array_flip($collection->getPrimaryKey()))
				: ($record === null ? $after : []);
		} elseif ($command instanceof UpdateCommand) {
			$operation = FlushChangeOperation::Update;
			$identity = $command->getIdentity();
			if ($result->getAffectedRows() === 0) {
				$after = [];
				$before = [];
			} else {
				$after = array_replace($command->getChanges(), $result->getGeneratedValues());
				$before = array_intersect_key($original, $after);
			}
		} elseif ($command instanceof DeleteCommand) {
			$operation = FlushChangeOperation::Delete;
			$identity = $command->getIdentity();
			$before = $result->getAffectedRows() === 0 ? [] : $identity + $original;
		} else {
			throw new InvalidCommandException(sprintf(
				"Unsupported persistence command '%s'.",
				$command::class,
			));
		}

		$changedFields = $result->getAffectedRows() === 0
			? []
			: array_keys($operation === FlushChangeOperation::Delete ? $before : $after);
		[$identity, $missingIdentity] = HistoryValue::snapshot($identity);
		[$before, $missingBefore] = HistoryValue::snapshot($before);
		[$after, $missingAfter] = HistoryValue::snapshot($after);
		$unavailable = array_filter(['identity' => $missingIdentity, 'before' => $missingBefore, 'after' => $missingAfter]);

		return new self(
			$collection,
			$operation,
			$source,
			$command::class,
			$result->getAffectedRows(),
			$identity,
			$before,
			$after,
			$changedFields,
			$unavailable,
			self::computeIrreversibleReason(
				$collection,
				$operation,
				$source,
				$result->getAffectedRows(),
				$identity,
				$before,
				$after,
				$unavailable,
			),
		);
	}

	public function getCollection(): CollectionInterface
	{
		return $this->collection;
	}

	public function isReversible(): bool
	{
		return $this->irreversibleReason === null;
	}

	/** @internal */
	public function inverse(): ?RowCommand
	{
		if (! $this->isReversible()) {
			throw new HistoryRollbackException(sprintf(
				"Cannot reverse %s on collection '%s': %s",
				$this->operation->value,
				$this->collection->getName(),
				$this->irreversibleReason,
			));
		}
		if ($this->affectedRows === 0) {
			return null;
		}

		return match ($this->operation) {
			FlushChangeOperation::Insert => new DeleteCommand($this->collection, $this->identity),
			FlushChangeOperation::Update => new UpdateCommand($this->collection, $this->identity, $this->before),
			FlushChangeOperation::Delete => new InsertCommand($this->collection, $this->before),
		};
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'operation' => $this->operation->value,
			'source' => $this->source->value,
			'commandType' => HistoryValue::forArray($this->commandType),
			'collection' => HistoryValue::forArray($this->collection->getName()),
			'affectedRows' => $this->affectedRows,
			'identity' => HistoryValue::forArray($this->identity),
			'before' => HistoryValue::forArray($this->before),
			'after' => HistoryValue::forArray($this->after),
			'changedFields' => HistoryValue::forArray($this->changedFields),
			'unavailableFields' => HistoryValue::forArray($this->unavailableFields),
			'reversible' => $this->isReversible(),
			'irreversibleReason' => HistoryValue::forArray($this->irreversibleReason),
		];
	}

	/**
	 * @param array<string, mixed> $identity
	 * @param array<string, mixed> $before
	 * @param array<string, mixed> $after
	 * @param array<string, list<string>> $unavailable
	 */
	private static function computeIrreversibleReason(
		CollectionInterface $collection,
		FlushChangeOperation $operation,
		FlushChangeSource $source,
		int $affectedRows,
		array $identity,
		array $before,
		array $after,
		array $unavailable,
	): ?string {
		if ($affectedRows === 0) {
			return null;
		}
		if ($affectedRows !== 1) {
			return 'The command affected more than one row.';
		}
		if ($unavailable !== []) {
			return 'One or more command values could not be safely snapshotted.';
		}

		$fields = array_flip($collection->getFields()->getNames());
		if ($collection->hasPrimaryKey()) {
			foreach ($collection->getPrimaryKey() as $field) {
				if (! is_scalar($identity[$field] ?? null)) {
					return 'The resolved primary key is incomplete.';
				}
			}
		} elseif ($source === FlushChangeSource::Record || $operation === FlushChangeOperation::Update || $identity === [] || array_diff_key($fields, $identity) !== []) {
			return 'The command has no resolved primary key or complete extra-row identity.';
		}

		if ($operation === FlushChangeOperation::Delete && array_diff_key($fields, $before) !== []) {
			return 'A complete prior row snapshot is required to restore a delete.';
		}
		if ($operation === FlushChangeOperation::Update) {
			$missing = array_diff_key($after, $before);
			if ($missing !== []) {
				return 'Missing prior values for updated fields: ' . implode(', ', array_keys($missing)) . '.';
			}
			if (array_intersect_key($identity, $after) !== []) {
				return 'The update changed or regenerated an identity field.';
			}
			foreach ($collection->getFields() as $field) {
				if ($field->isDatabaseGenerated() && $field->isGeneratedWhen(When::UPDATE)) {
					return 'An update may regenerate database-managed fields during compensation.';
				}
			}
		}

		return null;
	}
}
