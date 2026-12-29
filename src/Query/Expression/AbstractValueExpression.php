<?php

declare(strict_types=1);

namespace ON\Data\Query\Expression;

use LogicException;
use ON\Data\Query\Condition\ComparisonCondition;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\ExpressionFactory;
use ON\Data\Query\Sort\Sort;
use ON\Data\Query\SourceMap;
use function ON\Data\Query\x;

abstract class AbstractValueExpression implements ValueExpressionInterface
{
	/** @return list<ValueExpressionInterface> */
	public function getScalarInputs(): array
	{
		return [];
	}

	public function getSelectionKey(): string
	{
		throw new LogicException(sprintf(
			'Expression %s cannot provide a selection key without an alias.',
			static::class,
		));
	}

	public function rebind(SourceMap $sources): self
	{
		return $this;
	}

	final public function as(string $alias): AliasedExpression
	{
		return new AliasedExpression($this, $alias);
	}

	final public function upper(): ValueOperationExpression
	{
		return $this->factory()->upper($this);
	}

	final public function lower(): ValueOperationExpression
	{
		return $this->factory()->lower($this);
	}

	final public function asc(): Sort
	{
		return $this->factory()->asc($this);
	}

	final public function desc(): Sort
	{
		return $this->factory()->desc($this);
	}

	final public function eq(mixed $right): ConditionInterface
	{
		return $this->factory()->eq($this, $right);
	}

	final public function neq(mixed $right): ConditionInterface
	{
		return $this->factory()->neq($this, $right);
	}

	final public function gt(mixed $right): ConditionInterface
	{
		return $this->factory()->gt($this, $right);
	}

	final public function gte(mixed $right): ConditionInterface
	{
		return $this->factory()->gte($this, $right);
	}

	final public function lt(mixed $right): ConditionInterface
	{
		return $this->factory()->lt($this, $right);
	}

	final public function lte(mixed $right): ConditionInterface
	{
		return $this->factory()->lte($this, $right);
	}

	final public function like(mixed $pattern): ComparisonCondition
	{
		return $this->factory()->like($this, $pattern);
	}

	final public function notLike(mixed $pattern): ComparisonCondition
	{
		return $this->factory()->notLike($this, $pattern);
	}

	final public function contains(string $value): ComparisonCondition
	{
		return $this->factory()->contains($this, $value);
	}

	final public function notContains(string $value): ComparisonCondition
	{
		return $this->factory()->notContains($this, $value);
	}

	final public function startsWith(string $value): ComparisonCondition
	{
		return $this->factory()->startsWith($this, $value);
	}

	final public function endsWith(string $value): ComparisonCondition
	{
		return $this->factory()->endsWith($this, $value);
	}

	private function factory(): ExpressionFactory
	{
		return x();
	}
}
