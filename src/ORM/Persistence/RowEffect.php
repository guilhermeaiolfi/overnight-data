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
	 * @param array<string, mixed> $values
	 * @param list<RowTarget|RecordSnapshot> $after
	 * @param list<RowTarget|RecordSnapshot> $before
	 */
	public static function insert(
		RowTarget|RecordSnapshot $target,
		array $values = [],
		?ExpectedAffectedRows $expectedAffectedRows = null,
		array $after = [],
		array $before = [],
	): self {
		return new self(
			RowEffectOperation::Insert,
			$target,
			$values,
			[],
			null,
			$expectedAffectedRows,
			$after,
			$before,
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
		return new self(
			RowEffectOperation::Update,
			$target,
			$values,
			$conditions,
			$fieldSource,
			$expectedAffectedRows,
			$after,
			$before,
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
		return new self(
			RowEffectOperation::Delete,
			$target,
			[],
			$conditions,
			$fieldSource,
			$expectedAffectedRows,
			$after,
			$before,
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

		return new self(
			$this->operation,
			$this->target,
			$this->values,
			[...$this->conditions, ...$conditions],
			$this->fieldSource,
			$this->expectedAffectedRows,
			$this->after,
			$this->before,
			$this->valueAgreements,
		);
	}

	public function after(RowTarget|RecordSnapshot ...$targets): self
	{
		return new self(
			$this->operation,
			$this->target,
			$this->values,
			$this->conditions,
			$this->fieldSource,
			$this->expectedAffectedRows,
			[...$this->after, ...$targets],
			$this->before,
			$this->valueAgreements,
		);
	}

	public function before(RowTarget|RecordSnapshot ...$targets): self
	{
		return new self(
			$this->operation,
			$this->target,
			$this->values,
			$this->conditions,
			$this->fieldSource,
			$this->expectedAffectedRows,
			$this->after,
			[...$this->before, ...$targets],
			$this->valueAgreements,
		);
	}

	public function expect(ExpectedAffectedRows $expectedAffectedRows): self
	{
		return new self(
			$this->operation,
			$this->target,
			$this->values,
			$this->conditions,
			$this->fieldSource,
			$expectedAffectedRows,
			$this->after,
			$this->before,
			$this->valueAgreements,
		);
	}

	public function requireSameValue(string $field, mixed $value): self
	{
		if ($field === '') {
			throw new InvalidCommandException('Value agreement field name cannot be empty.');
		}

		return new self(
			$this->operation,
			$this->target,
			$this->values,
			$this->conditions,
			$this->fieldSource,
			$this->expectedAffectedRows,
			$this->after,
			$this->before,
			[...$this->valueAgreements, ['field' => $field, 'value' => $value]],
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
