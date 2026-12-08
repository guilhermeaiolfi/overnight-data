<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\Query\CollectionFieldSource;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\Expression\FieldRef;

/** Base for row mutations that filter affected rows via WHERE conditions. */
abstract class ConditionalRowCommand extends RowCommand
{
	private readonly CollectionFieldSource $fieldSource;

	/** @var list<ConditionInterface> */
	private array $conditions;

	/**
	 * @param array<string, array<string, mixed>> $slots
	 * @param list<ConditionInterface> $conditions
	 */
	protected function __construct(
		CollectionInterface $collection,
		string $operation,
		array $slots,
		?ExpectedAffectedRows $expectedAffectedRows,
		array $conditions = [],
		?CollectionFieldSource $fieldSource = null,
	) {
		if ($fieldSource !== null && $fieldSource->getCollection() !== $collection) {
			throw new InvalidCommandException(sprintf(
				"Persistence command for collection '%s' cannot use a field source for '%s'.",
				$collection->getName(),
				$fieldSource->getCollection()->getName(),
			));
		}

		parent::__construct($collection, $operation, $slots, $expectedAffectedRows);
		$this->fieldSource = $fieldSource ?? new CollectionFieldSource($collection);
		$this->conditions = array_values($conditions);
	}

	public function field(string $name): FieldRef
	{
		return $this->fieldSource->field($name);
	}

	public function __get(string $name): FieldRef
	{
		return $this->field($name);
	}

	public function where(ConditionInterface ...$conditions): static
	{
		if ($conditions === []) {
			throw new InvalidArgumentException(sprintf('%s::where() requires at least one condition.', static::class));
		}

		array_push($this->conditions, ...$conditions);

		return $this;
	}

	/**
	 * @return list<ConditionInterface>
	 */
	public function getConditions(): array
	{
		return $this->conditions;
	}

	/** @internal */
	public function getFieldSource(): CollectionFieldSource
	{
		return $this->fieldSource;
	}
}
