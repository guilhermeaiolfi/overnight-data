<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Exception\InvalidCommandException;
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

	/** @return array<string, array<string, mixed>> */
	public function getValueSlots(): array
	{
		return $this->slots;
	}
}
