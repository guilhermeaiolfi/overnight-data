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
	private RowTarget $target;

	/** @var list<ConditionInterface> */
	private array $conditions;

	private CollectionFieldSource $fieldSource;

	private ExpectedAffectedRows $expectedAffectedRows;

	/** @var list<RowTarget> */
	private array $after;

	/** @var list<RowTarget> */
	private array $before;

	/** @var list<array{field: string, value: mixed}> */
	private array $valueAgreements;

	/**
	 * @param array<string, mixed> $values
	 * @param list<ConditionInterface> $conditions
	 * @param list<RowTarget|RecordSnapshot> $after
	 * @param list<RowTarget|RecordSnapshot> $before
	 * @param list<array{field: string, value: mixed}> $valueAgreements
	 */
	private function __construct(
		private RowEffectOperation $operation,
		RowTarget|RecordSnapshot $target,
		private array $values,
		array $conditions = [],
		?CollectionFieldSource $fieldSource = null,
		?ExpectedAffectedRows $expectedAffectedRows = null,
		array $after = [],
		array $before = [],
		array $valueAgreements = [],
	) {
		$this->target = self::normalizeTarget($target);
		$collection = $this->target->getCollection();

		if ($fieldSource !== null && $fieldSource->getCollection() !== $collection) {
			throw new InvalidCommandException(sprintf(
				"Row effect for collection '%s' cannot use a field source for '%s'.",
				$collection->getName(),
				$fieldSource->getCollection()->getName(),
			));
		}

		if ($operation === RowEffectOperation::Insert && $conditions !== []) {
			throw new InvalidCommandException('Insert row effects cannot carry WHERE conditions.');
		}

		if ($operation === RowEffectOperation::Update && $values === []) {
			throw new InvalidCommandException('Update row effect values cannot be empty.');
		}

		$this->conditions = array_values($conditions);
		$this->fieldSource = $fieldSource ?? new CollectionFieldSource($collection);
		$this->expectedAffectedRows = $expectedAffectedRows ?? ExpectedAffectedRows::exactly(1);
		$this->after = array_map(self::normalizeTarget(...), array_values($after));
		$this->before = array_map(self::normalizeTarget(...), array_values($before));
		$this->valueAgreements = array_values($valueAgreements);
	}

	/**
	 * @param array<string, mixed>|null $values
	 * @param list<RowTarget|RecordSnapshot> $after
	 * @param list<RowTarget|RecordSnapshot> $before
	 */
	public static function insert(
		RowTarget|RecordSnapshot $target,
		?array $values = null,
		?ExpectedAffectedRows $expectedAffectedRows = null,
		array $after = [],
		array $before = [],
	): self {
		$normalizedTarget = self::normalizeTarget($target);
		$resolvedValues = $values ?? ($normalizedTarget->isUnique() ? $normalizedTarget->getFields() : []);

		return new self(
			RowEffectOperation::Insert,
			$normalizedTarget,
			$resolvedValues,
			[],
			null,
			$expectedAffectedRows,
			$after,
			$before,
			$normalizedTarget->getValueAgreements(),
		);
	}

	/**
	 * @param array<string, mixed> $values
	 * @param list<ConditionInterface> $conditions
	 * @param list<RowTarget|RecordSnapshot> $after
	 * @param list<RowTarget|RecordSnapshot> $before
	 */
	public static function update(
		RowTarget|RecordSnapshot $target,
		array $values = [],
		array $conditions = [],
		?ExpectedAffectedRows $expectedAffectedRows = null,
		?CollectionFieldSource $fieldSource = null,
		array $after = [],
		array $before = [],
	): self {
		$normalizedTarget = self::normalizeTarget($target);

		return new self(
			RowEffectOperation::Update,
			$normalizedTarget,
			$values,
			$conditions,
			$fieldSource,
			$expectedAffectedRows,
			$after,
			$before,
			$normalizedTarget->getValueAgreements(),
		);
	}

	/**
	 * @param list<ConditionInterface> $conditions
	 * @param list<RowTarget|RecordSnapshot> $after
	 * @param list<RowTarget|RecordSnapshot> $before
	 */
	public static function delete(
		RowTarget|RecordSnapshot $target,
		array $conditions = [],
		?ExpectedAffectedRows $expectedAffectedRows = null,
		?CollectionFieldSource $fieldSource = null,
		array $after = [],
		array $before = [],
	): self {
		$normalizedTarget = self::normalizeTarget($target);

		return new self(
			RowEffectOperation::Delete,
			$normalizedTarget,
			[],
			$conditions,
			$fieldSource,
			$expectedAffectedRows,
			$after,
			$before,
			$normalizedTarget->getValueAgreements(),
		);
	}

	public function field(string $name): FieldRef
	{
		return $this->fieldSource->field($name);
	}

	public function __get(string $name): FieldRef
	{
		return $this->field($name);
	}

	public function where(ConditionInterface ...$conditions): self
	{
		if ($this->operation === RowEffectOperation::Insert) {
			throw new InvalidCommandException('Insert row effects cannot carry WHERE conditions.');
		}

		if ($conditions === []) {
			throw new InvalidArgumentException(sprintf('%s::where() requires at least one condition.', self::class));
		}

		return $this->with(conditions: [...$this->conditions, ...$conditions]);
	}

	public function after(RowTarget|RecordSnapshot ...$targets): self
	{
		return $this->with(after: [...$this->after, ...$targets]);
	}

	public function before(RowTarget|RecordSnapshot ...$targets): self
	{
		return $this->with(before: [...$this->before, ...$targets]);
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

	/**
	 * @param list<ConditionInterface>|null $conditions
	 * @param list<RowTarget|RecordSnapshot>|null $after
	 * @param list<RowTarget|RecordSnapshot>|null $before
	 * @param list<array{field: string, value: mixed}>|null $valueAgreements
	 */
	private function with(
		?array $conditions = null,
		?ExpectedAffectedRows $expectedAffectedRows = null,
		?array $after = null,
		?array $before = null,
		?array $valueAgreements = null,
	): self {
		return new self(
			$this->operation,
			$this->target,
			$this->values,
			$conditions ?? $this->conditions,
			$this->fieldSource,
			$expectedAffectedRows ?? $this->expectedAffectedRows,
			$after ?? $this->after,
			$before ?? $this->before,
			$valueAgreements ?? $this->valueAgreements,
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
		return $this->target->getCollection();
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
	 * @return list<RowTarget>
	 */
	public function getAfter(): array
	{
		return $this->after;
	}

	/**
	 * @return list<RowTarget>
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

	private static function normalizeTarget(RowTarget|RecordSnapshot $target): RowTarget
	{
		return $target instanceof RowTarget ? $target : RowTarget::record($target);
	}
}
