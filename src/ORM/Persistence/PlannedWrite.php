<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\Query\CollectionFieldSource;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\Expression\FieldRef;

final readonly class PlannedWrite
{
	public bool $removesRecord;

	/**
	 * @param array<string, mixed> $uniqueIdentity
	 * @param array<string, mixed> $values
	 * @param list<ConditionInterface> $conditions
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
		public array $deferredValueAgreements = [],
		public array $origins = [],
		public array $fieldOrigins = [],
		?bool $removesRecord = null,
	) {
		$this->removesRecord = $removesRecord ?? ($operation === RowEffectOperation::Delete);

		if ($this->record !== null && $this->uniqueIdentity !== []) {
			throw new InvalidCommandException('Planned write cannot target both a record snapshot and a unique identity.');
		}

		if ($this->record !== null && $this->record->getCollection() !== $this->collection) {
			throw new InvalidCommandException(sprintf(
				"Planned write for collection '%s' cannot target a record from '%s'.",
				$this->collection->getName(),
				$this->record->getCollection()->getName(),
			));
		}

		if ($this->operation === RowEffectOperation::Insert) {
			if ($this->conditions !== []) {
				throw new InvalidCommandException('Insert planned writes cannot carry WHERE conditions.');
			}

			if ($this->removesRecord) {
				throw new InvalidCommandException('Insert planned writes cannot mark removesRecord as true.');
			}

			return;
		}

		if ($this->record === null && $this->uniqueIdentity === []) {
			throw new InvalidCommandException(sprintf(
				'%s planned write must target a record snapshot or a unique identity.',
				ucfirst($this->operation->value),
			));
		}

		if ($this->record !== null && ! $this->record->hasKey()) {
			throw new InvalidCommandException(sprintf(
				"%s planned write for collection '%s' cannot target a record without a key.",
				ucfirst($this->operation->value),
				$this->collection->getName(),
			));
		}

		if ($this->operation === RowEffectOperation::Update) {
			if ($this->values === []) {
				throw new InvalidCommandException('Update planned write values cannot be empty.');
			}

			return;
		}

		if (! $this->removesRecord) {
			throw new InvalidCommandException('Delete planned writes must mark removesRecord as true.');
		}

		if ($this->values !== []) {
			throw new InvalidCommandException('Delete planned write values must be empty.');
		}
	}

	/**
	 * @param array<string, mixed> $values
	 * @param RecordSnapshot|array<string, mixed>|null $target
	 */
	public static function insert(
		CollectionInterface $collection,
		array $values = [],
		?ExpectedAffectedRows $expectedAffectedRows = null,
		?string $origin = null,
		RecordSnapshot|array|null $target = null,
	): self {
		$resolvedOrigin = $origin ?? 'transform';
		[$record, $uniqueIdentity] = self::resolveOptionalTarget($target);

		return new self(
			RowEffectOperation::Insert,
			$collection,
			$record,
			$uniqueIdentity,
			$values,
			[],
			$expectedAffectedRows ?? ExpectedAffectedRows::exactly(1),
			[],
			[$resolvedOrigin],
			self::fillFieldOrigins($values, $resolvedOrigin),
			false,
		);
	}

	/**
	 * @param RecordSnapshot|array<string, mixed> $target
	 * @param array<string, mixed> $values
	 * @param list<ConditionInterface> $conditions
	 */
	public static function update(
		CollectionInterface $collection,
		RecordSnapshot|array $target,
		array $values,
		array $conditions = [],
		?ExpectedAffectedRows $expectedAffectedRows = null,
		?string $origin = null,
		bool $removesRecord = false,
	): self {
		$resolvedOrigin = $origin ?? 'transform';
		[$record, $uniqueIdentity] = self::resolveTarget($target);

		return new self(
			RowEffectOperation::Update,
			$collection,
			$record,
			$uniqueIdentity,
			$values,
			array_values($conditions),
			$expectedAffectedRows ?? ExpectedAffectedRows::exactly(1),
			[],
			[$resolvedOrigin],
			self::fillFieldOrigins($values, $resolvedOrigin),
			$removesRecord,
		);
	}

	/**
	 * @param RecordSnapshot|array<string, mixed> $target
	 * @param list<ConditionInterface> $conditions
	 */
	public static function delete(
		CollectionInterface $collection,
		RecordSnapshot|array $target,
		array $conditions = [],
		?ExpectedAffectedRows $expectedAffectedRows = null,
		?string $origin = null,
	): self {
		$resolvedOrigin = $origin ?? 'transform';
		[$record, $uniqueIdentity] = self::resolveTarget($target);

		return new self(
			RowEffectOperation::Delete,
			$collection,
			$record,
			$uniqueIdentity,
			[],
			array_values($conditions),
			$expectedAffectedRows ?? ExpectedAffectedRows::exactly(1),
			[],
			[$resolvedOrigin],
			[],
			true,
		);
	}

	public function field(string $name): FieldRef
	{
		return (new CollectionFieldSource($this->collection))->field($name);
	}

	public function withValue(string $field, mixed $value, ?string $origin = null): self
	{
		return $this->withValues([$field => $value], $origin);
	}

	/**
	 * @param array<string, mixed> $values
	 */
	public function withValues(array $values, ?string $origin = null): self
	{
		$resolvedOrigin = $origin ?? 'transform';
		$fieldOrigins = $this->fieldOrigins;
		foreach (array_keys($values) as $field) {
			$fieldOrigins[(string) $field] = $resolvedOrigin;
		}

		return new self(
			$this->operation,
			$this->collection,
			$this->record,
			$this->uniqueIdentity,
			array_replace($this->values, $values),
			$this->conditions,
			$this->expectedAffectedRows,
			$this->deferredValueAgreements,
			self::appendOrigin($this->origins, $resolvedOrigin),
			$fieldOrigins,
			$this->removesRecord,
		);
	}

	public function where(ConditionInterface ...$conditions): self
	{
		if ($conditions === []) {
			throw new InvalidArgumentException(sprintf('%s::where() requires at least one condition.', self::class));
		}

		return new self(
			$this->operation,
			$this->collection,
			$this->record,
			$this->uniqueIdentity,
			$this->values,
			[...$this->conditions, ...array_values($conditions)],
			$this->expectedAffectedRows,
			$this->deferredValueAgreements,
			$this->origins,
			$this->fieldOrigins,
			$this->removesRecord,
		);
	}

	public function withExpectedAffectedRows(ExpectedAffectedRows $expectedAffectedRows): self
	{
		return new self(
			$this->operation,
			$this->collection,
			$this->record,
			$this->uniqueIdentity,
			$this->values,
			$this->conditions,
			$expectedAffectedRows,
			$this->deferredValueAgreements,
			$this->origins,
			$this->fieldOrigins,
			$this->removesRecord,
		);
	}

	/**
	 * @param list<array{field: string, value: mixed}> $deferredValueAgreements
	 */
	public function withDeferredValueAgreements(array $deferredValueAgreements): self
	{
		return new self(
			$this->operation,
			$this->collection,
			$this->record,
			$this->uniqueIdentity,
			$this->values,
			$this->conditions,
			$this->expectedAffectedRows,
			array_values($deferredValueAgreements),
			$this->origins,
			$this->fieldOrigins,
			$this->removesRecord,
		);
	}

	public function withRemovesRecord(bool $removesRecord): self
	{
		return new self(
			$this->operation,
			$this->collection,
			$this->record,
			$this->uniqueIdentity,
			$this->values,
			$this->conditions,
			$this->expectedAffectedRows,
			$this->deferredValueAgreements,
			$this->origins,
			$this->fieldOrigins,
			$removesRecord,
		);
	}

	/**
	 * @param array<string, mixed> $values
	 * @param list<ConditionInterface> $conditions
	 */
	public function toUpdate(
		array $values,
		array $conditions = [],
		?bool $removesRecord = null,
		?ExpectedAffectedRows $expectedAffectedRows = null,
		?string $origin = null,
	): self {
		if ($this->operation === RowEffectOperation::Insert) {
			throw new InvalidCommandException('Cannot convert an insert planned write to an update.');
		}

		$resolvedOrigin = $origin ?? 'transform';
		$nextValues = $this->operation === RowEffectOperation::Delete
			? $values
			: array_replace($this->values, $values);
		$fieldOrigins = $this->fieldOrigins;
		foreach (array_keys($values) as $field) {
			$fieldOrigins[(string) $field] = $resolvedOrigin;
		}

		return new self(
			RowEffectOperation::Update,
			$this->collection,
			$this->record,
			$this->uniqueIdentity,
			$nextValues,
			[...$this->conditions, ...array_values($conditions)],
			$expectedAffectedRows ?? $this->expectedAffectedRows,
			$this->deferredValueAgreements,
			self::appendOrigin($this->origins, $resolvedOrigin),
			$fieldOrigins,
			$removesRecord ?? $this->removesRecord,
		);
	}

	/**
	 * @param RecordSnapshot|array<string, mixed>|null $target
	 * @return array{0: ?RecordSnapshot, 1: array<string, mixed>}
	 */
	private static function resolveOptionalTarget(RecordSnapshot|array|null $target): array
	{
		if ($target === null) {
			return [null, []];
		}

		return self::resolveTarget($target);
	}

	/**
	 * @param RecordSnapshot|array<string, mixed> $target
	 * @return array{0: ?RecordSnapshot, 1: array<string, mixed>}
	 */
	private static function resolveTarget(RecordSnapshot|array $target): array
	{
		if ($target instanceof RecordSnapshot) {
			return [$target, []];
		}

		return [null, $target];
	}

	/**
	 * @param list<string> $origins
	 * @return list<string>
	 */
	private static function appendOrigin(array $origins, string $origin): array
	{
		if (in_array($origin, $origins, true)) {
			return $origins;
		}

		$origins[] = $origin;

		return $origins;
	}

	/**
	 * @param array<string, mixed> $values
	 * @return array<string, string>
	 */
	private static function fillFieldOrigins(array $values, string $origin): array
	{
		$fieldOrigins = [];
		foreach (array_keys($values) as $field) {
			$fieldOrigins[(string) $field] = $origin;
		}

		return $fieldOrigins;
	}
}
