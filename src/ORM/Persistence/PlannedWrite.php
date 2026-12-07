<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\Query\CollectionFieldSource;
use ON\Data\Query\Condition\ConditionInterface;

final readonly class PlannedWrite
{
	/**
	 * @param array<string, mixed> $uniqueIdentity
	 * @param array<string, mixed> $values
	 * @param list<array{condition: ConditionInterface, fieldSource: CollectionFieldSource}> $conditions
	 * @param list<array{field: string, value: mixed}> $deferredValueAgreements
	 * @param list<string> $origins
	 * @param array<string, string> $fieldOrigins
	 */
	public function __construct(
		public RowEffectOperation $operation,
		public CollectionInterface $collection,
		public ?RecordSnapshot $record,
		public array $uniqueIdentity,
		public array $values,
		public array $conditions,
		public ExpectedAffectedRows $expectedAffectedRows,
		public array $deferredValueAgreements,
		public array $origins,
		public bool $evictOnZeroRows = false,
		public array $fieldOrigins = [],
	) {
	}
}
