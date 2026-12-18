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

final readonly class RowEffect
{
	public CollectionInterface $collection;

	public RowTarget $target;

	public ?RecordSnapshot $record;

	/** @var array<string, mixed> */
	public array $uniqueIdentity;

	/** @var array<string, mixed> */
	public array $values;

	/** @var list<ConditionInterface> */
	public array $conditions;

	public ExpectedAffectedRows $expectedAffectedRows;

	/** @var list<array{field: string, value: mixed}> */
	public array $valueAgreements;

	/** @var list<string> */
	public array $origins;

	/** @var array<string, string> */
	public array $fieldOrigins;

	public bool $removesRecord;

	/** @var list<RowTarget|int> */
	public array $before;

	/** @var list<RowTarget|int> */
	public array $after;

	private CollectionFieldSource $fieldSource;

	/**
	 * @param array<string, mixed> $values
	 * @param list<ConditionInterface> $conditions
	 * @param list<RowTarget|RecordSnapshot|int> $after
	 * @param list<RowTarget|RecordSnapshot|int> $before
	 * @param list<array{field: string, value: mixed}> $valueAgreements
	 * @param list<string> $origins
	 * @param array<string, string> $fieldOrigins
	 */
	public function __construct(
		public RowEffectOperation $operation,
		RowTarget|RecordSnapshot|CollectionInterface $target,
		array $values = [],
		array $conditions = [],
		?ExpectedAffectedRows $expectedAffectedRows = null,
		?CollectionFieldSource $fieldSource = null,
		array $after = [],
		array $before = [],
		array $valueAgreements = [],
		array $origins = [],
		array $fieldOrigins = [],
		?bool $removesRecord = null,
		public ?string $relationOwnerHash = null,
	) {
		$normalizedTarget = self::normalizeTarget($target);
		$collection = $normalizedTarget->getCollection();
		$resolvedRemovesRecord = $removesRecord ?? ($operation === RowEffectOperation::Delete);

		if ($fieldSource !== null && $fieldSource->getCollection() !== $collection) {
			throw new InvalidCommandException(sprintf(
				"Row effect for collection '%s' cannot use a field source for '%s'.",
				$collection->getName(),
				$fieldSource->getCollection()->getName(),
			));
		}

		if ($operation === RowEffectOperation::Insert) {
			if ($conditions !== []) {
				throw new InvalidCommandException('Insert row effects cannot carry WHERE conditions.');
			}

			if ($resolvedRemovesRecord) {
				throw new InvalidCommandException('Insert row effects cannot mark removesRecord as true.');
			}
		} else {
			if ($normalizedTarget->isAnonymous()) {
				throw new InvalidCommandException(sprintf(
					'%s row effect must target a record snapshot or a unique identity.',
					ucfirst($operation->value),
				));
			}

			if ($operation === RowEffectOperation::Update && $values === []) {
				throw new InvalidCommandException('Update row effect values cannot be empty.');
			}

			if ($operation === RowEffectOperation::Delete) {
				if (! $resolvedRemovesRecord) {
					throw new InvalidCommandException('Delete row effects must mark removesRecord as true.');
				}

				if ($values !== []) {
					throw new InvalidCommandException('Delete row effect values must be empty.');
				}
			}
		}

		$this->collection = $collection;
		$this->target = $normalizedTarget;
		$this->record = $normalizedTarget->getRecord();
		$this->uniqueIdentity = $normalizedTarget->getFields();
		$this->values = $values;
		$this->conditions = array_values($conditions);
		$this->fieldSource = $fieldSource ?? new CollectionFieldSource($collection);
		$this->expectedAffectedRows = $expectedAffectedRows ?? ExpectedAffectedRows::exactly(1);
		$this->after = self::normalizeOrderTargets($after, 'after');
		$this->before = self::normalizeOrderTargets($before, 'before');
		$this->valueAgreements = array_values($valueAgreements);
		$this->origins = array_values($origins);
		$this->fieldOrigins = $fieldOrigins;
		$this->removesRecord = $resolvedRemovesRecord;
	}

	/**
	 * @param array<string, mixed>|null $values
	 * @param list<RowTarget|RecordSnapshot|int> $after
	 * @param list<RowTarget|RecordSnapshot|int> $before
	 */
	public static function insert(
		RowTarget|RecordSnapshot|CollectionInterface $target,
		?array $values = null,
		?ExpectedAffectedRows $expectedAffectedRows = null,
		array $after = [],
		array $before = [],
		?string $origin = null,
	): self {
		$normalizedTarget = self::normalizeTarget($target);
		$resolvedValues = $values ?? ($normalizedTarget->isUnique() ? $normalizedTarget->getFields() : []);

		return new self(
			RowEffectOperation::Insert,
			$normalizedTarget,
			$resolvedValues,
			[],
			$expectedAffectedRows,
			null,
			$after,
			$before,
			$normalizedTarget->getValueAgreements(),
			$origin !== null ? [$origin] : [],
			$origin !== null ? self::fillFieldOrigins($resolvedValues, $origin) : [],
			false,
		);
	}

	/**
	 * @param array<string, mixed> $values
	 * @param list<ConditionInterface> $conditions
	 * @param list<RowTarget|RecordSnapshot|int> $after
	 * @param list<RowTarget|RecordSnapshot|int> $before
	 */
	public static function update(
		RowTarget|RecordSnapshot $target,
		array $values = [],
		array $conditions = [],
		?ExpectedAffectedRows $expectedAffectedRows = null,
		?CollectionFieldSource $fieldSource = null,
		array $after = [],
		array $before = [],
		bool $removesRecord = false,
		?string $origin = null,
	): self {
		$normalizedTarget = self::normalizeTarget($target);

		return new self(
			RowEffectOperation::Update,
			$normalizedTarget,
			$values,
			$conditions,
			$expectedAffectedRows,
			$fieldSource,
			$after,
			$before,
			$normalizedTarget->getValueAgreements(),
			$origin !== null ? [$origin] : [],
			$origin !== null ? self::fillFieldOrigins($values, $origin) : [],
			$removesRecord,
		);
	}

	/**
	 * @param list<ConditionInterface> $conditions
	 * @param list<RowTarget|RecordSnapshot|int> $after
	 * @param list<RowTarget|RecordSnapshot|int> $before
	 */
	public static function delete(
		RowTarget|RecordSnapshot $target,
		array $conditions = [],
		?ExpectedAffectedRows $expectedAffectedRows = null,
		?CollectionFieldSource $fieldSource = null,
		array $after = [],
		array $before = [],
		?string $origin = null,
	): self {
		$normalizedTarget = self::normalizeTarget($target);

		return new self(
			RowEffectOperation::Delete,
			$normalizedTarget,
			[],
			$conditions,
			$expectedAffectedRows,
			$fieldSource,
			$after,
			$before,
			$normalizedTarget->getValueAgreements(),
			$origin !== null ? [$origin] : [],
			[],
			true,
		);
	}

	/** @internal Validates that non-insert effects do not target a keyless record snapshot. */
	public function assertExecutableTarget(): void
	{
		if ($this->operation === RowEffectOperation::Insert) {
			return;
		}

		if ($this->record !== null && ! $this->record->hasKey()) {
			throw new InvalidCommandException(sprintf(
				"%s row effect for collection '%s' cannot target a record without a key.",
				ucfirst($this->operation->value),
				$this->collection->getName(),
			));
		}
	}

	public function field(string $name): FieldRef
	{
		return $this->fieldSource->field($name);
	}

	public function where(ConditionInterface ...$conditions): self
	{
		if ($this->operation === RowEffectOperation::Insert) {
			throw new InvalidCommandException('Insert row effects cannot carry WHERE conditions.');
		}

		if ($conditions === []) {
			throw new InvalidArgumentException(sprintf('%s::where() requires at least one condition.', self::class));
		}

		return $this->with(conditions: [...$this->conditions, ...array_values($conditions)]);
	}

	public function after(RowTarget|RecordSnapshot|int ...$targets): self
	{
		return $this->with(after: [...$this->after, ...array_values($targets)]);
	}

	public function before(RowTarget|RecordSnapshot|int ...$targets): self
	{
		return $this->with(before: [...$this->before, ...array_values($targets)]);
	}

	public function expect(ExpectedAffectedRows $expectedAffectedRows): self
	{
		return $this->with(expectedAffectedRows: $expectedAffectedRows);
	}

	public function requireSameValue(string $field, mixed $value): self
	{
		if ($field === '') {
			throw new InvalidCommandException('Value agreement field name cannot be empty.');
		}

		return $this->with(valueAgreements: [...$this->valueAgreements, ['field' => $field, 'value' => $value]]);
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

		return $this->with(
			values: array_replace($this->values, $values),
			origins: self::appendOrigin($this->origins, $resolvedOrigin),
			fieldOrigins: $fieldOrigins,
		);
	}

	/**
	 * @param list<array{field: string, value: mixed}> $valueAgreements
	 */
	public function withValueAgreements(array $valueAgreements): self
	{
		return $this->with(valueAgreements: array_values($valueAgreements));
	}

	public function withRemovesRecord(bool $removesRecord): self
	{
		return $this->with(removesRecord: $removesRecord);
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
			throw new InvalidCommandException('Cannot convert an insert row effect to an update.');
		}

		$resolvedOrigin = $origin ?? 'transform';
		$nextValues = $this->operation === RowEffectOperation::Delete
			? $values
			: array_replace($this->values, $values);
		$fieldOrigins = $this->fieldOrigins;
		foreach (array_keys($values) as $field) {
			$fieldOrigins[(string) $field] = $resolvedOrigin;
		}

		return $this->with(
			operation: RowEffectOperation::Update,
			values: $nextValues,
			conditions: [...$this->conditions, ...array_values($conditions)],
			expectedAffectedRows: $expectedAffectedRows ?? $this->expectedAffectedRows,
			origins: self::appendOrigin($this->origins, $resolvedOrigin),
			fieldOrigins: $fieldOrigins,
			removesRecord: $removesRecord ?? $this->removesRecord,
		);
	}

	public function getOperation(): RowEffectOperation
	{
		return $this->operation;
	}

	public function getTarget(): RowTarget
	{
		return $this->target;
	}

	public function getCollection(): CollectionInterface
	{
		return $this->collection;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getValues(): array
	{
		return $this->values;
	}

	/**
	 * @return list<ConditionInterface>
	 */
	public function getConditions(): array
	{
		return $this->conditions;
	}

	public function getFieldSource(): CollectionFieldSource
	{
		return $this->fieldSource;
	}

	public function getExpectedAffectedRows(): ExpectedAffectedRows
	{
		return $this->expectedAffectedRows;
	}

	/**
	 * @return list<RowTarget|int>
	 */
	public function getAfter(): array
	{
		return $this->after;
	}

	/**
	 * @return list<RowTarget|int>
	 */
	public function getBefore(): array
	{
		return $this->before;
	}

	/**
	 * @return list<array{field: string, value: mixed}>
	 */
	public function getValueAgreements(): array
	{
		return $this->valueAgreements;
	}

	/**
	 * @param array<string, mixed>|null $values
	 * @param list<ConditionInterface>|null $conditions
	 * @param list<RowTarget|RecordSnapshot|int>|null $after
	 * @param list<RowTarget|RecordSnapshot|int>|null $before
	 * @param list<array{field: string, value: mixed}>|null $valueAgreements
	 * @param list<string>|null $origins
	 * @param array<string, string>|null $fieldOrigins
	 */
	private function with(
		?RowEffectOperation $operation = null,
		?array $values = null,
		?array $conditions = null,
		?ExpectedAffectedRows $expectedAffectedRows = null,
		?array $after = null,
		?array $before = null,
		?array $valueAgreements = null,
		?array $origins = null,
		?array $fieldOrigins = null,
		?bool $removesRecord = null,
	): self {
		return new self(
			$operation ?? $this->operation,
			$this->target,
			$values ?? $this->values,
			$conditions ?? $this->conditions,
			$expectedAffectedRows ?? $this->expectedAffectedRows,
			$this->fieldSource,
			$after ?? $this->after,
			$before ?? $this->before,
			$valueAgreements ?? $this->valueAgreements,
			$origins ?? $this->origins,
			$fieldOrigins ?? $this->fieldOrigins,
			$removesRecord ?? $this->removesRecord,
			$this->relationOwnerHash,
		);
	}

	private static function normalizeTarget(RowTarget|RecordSnapshot|CollectionInterface $target): RowTarget
	{
		return match (true) {
			$target instanceof RowTarget => $target,
			$target instanceof RecordSnapshot => RowTarget::record($target),
			default => RowTarget::collection($target),
		};
	}

	/**
	 * @param list<RowTarget|RecordSnapshot|int> $targets
	 * @return list<RowTarget|int>
	 */
	private static function normalizeOrderTargets(array $targets, string $slot): array
	{
		$normalized = [];

		foreach ($targets as $target) {
			if ($target instanceof RowTarget || is_int($target)) {
				$normalized[] = $target;

				continue;
			}

			if ($target instanceof RecordSnapshot) {
				$normalized[] = RowTarget::record($target);

				continue;
			}

			throw new InvalidCommandException(sprintf(
				'Row effect %s constraint targets must be RowTarget, RecordSnapshot, or draft write IDs.',
				$slot,
			));
		}

		return $normalized;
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
