<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Internal;

use BackedEnum;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Persistence\ExpectedAffectedRows;
use ON\Data\Query\CollectionFieldSource;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\Condition\ConditionList;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Tag\ConditionTaggableTrait;
use ON\Data\Query\Tag\TagSet;

/** @internal Base for row mutations that filter affected rows via WHERE conditions. */
abstract class ConditionalRowCommand extends RowCommand
{
	use ConditionTaggableTrait;

	private readonly CollectionFieldSource $fieldSource;

	private readonly ConditionList $conditions;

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
		$this->conditions = new ConditionList();
		if ($conditions !== []) {
			$this->conditions->addAll(array_values($conditions), ConditionTag::USER);
		}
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

		[$tags, $meta] = $this->resolveActiveConditionContext();
		$this->conditions->addAll($conditions, $tags, $meta);

		return $this;
	}

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 */
	public function whereTagged(BackedEnum|string|array|TagSet $tags, ConditionInterface ...$conditions): static
	{
		if ($conditions === []) {
			throw new InvalidArgumentException(sprintf('%s::whereTagged() requires at least one condition.', static::class));
		}

		return $this->withConditionTags($tags, function () use ($conditions): void {
			$this->where(...$conditions);
		});
	}

	/** @internal */
	public function getFieldSource(): CollectionFieldSource
	{
		return $this->fieldSource;
	}
}
