<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Internal;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\RuntimeDefinition;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Exception\UnexpectedAffectedRowsException;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\CommandResult;
use ON\Data\ORM\Persistence\ExpectedAffectedRows;
use ON\Data\ORM\Record\ValueRef;

/** @internal Base for the built-in row mutations. */
abstract class RowCommand implements CommandInterface
{
	private readonly ExpectedAffectedRows $expectedAffectedRows;

	/** @var array<string, array<string, mixed>> */
	protected readonly array $slots;

	/** @param array<string, array<string, mixed>> $slots */
	protected function __construct(
		private readonly CollectionInterface $collection,
		public readonly string $operation,
		array $slots,
		?ExpectedAffectedRows $expectedAffectedRows,
	) {
		RuntimeDefinition::assertBuilt($collection, 'RowCommand');

		foreach ($slots as $slot => $values) {
			foreach ($values as $field => $value) {
				if ($value instanceof ValueRef) {
					throw new InvalidCommandException(sprintf(
						"Cannot construct %s command: %s field '%s' cannot contain a ValueRef; resolve references before building commands.",
						$operation,
						(string) $slot,
						(string) $field,
					));
				}
			}
		}

		$this->slots = $slots;
		$this->expectedAffectedRows = $expectedAffectedRows ?? ExpectedAffectedRows::exactly(1);
	}

	public function getCollection(): CollectionInterface
	{
		return $this->collection;
	}

	public function getExpectedAffectedRows(): ExpectedAffectedRows
	{
		return $this->expectedAffectedRows;
	}

	public function assertAffectedRows(CommandResult $result): void
	{
		$affectedRows = $result->getAffectedRows();

		if ($this->expectedAffectedRows->accepts($affectedRows)) {
			return;
		}

		$identity = $this->slots['identity'] ?? null;

		throw new UnexpectedAffectedRowsException(sprintf(
			"%s command for collection '%s'%s expected to affect %s, affected %d.",
			$this->operation,
			$this->collection->getName(),
			$identity === null ? '' : ' with identity ' . json_encode($identity),
			$this->expectedAffectedRows->describe(),
			$affectedRows,
		));
	}

	/** @return array<string, array<string, mixed>> */
	public function getValueSlots(): array
	{
		return $this->slots;
	}
}
