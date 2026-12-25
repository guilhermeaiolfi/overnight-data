<?php

declare(strict_types=1);

namespace ON\Data\Query\Expression;

use InvalidArgumentException;
use ON\Data\Query\SourceMap;

final class AggregateExpression extends AbstractValueExpression
{
	public function __construct(
		private readonly AggregateFunction $function,
		private readonly ValueExpressionInterface|StarExpression $expression,
	) {
		if (self::containsAggregateAtCurrentLevel($this->expression)) {
			throw new InvalidArgumentException('Aggregate expressions cannot be aggregated directly.');
		}

		if ($this->expression instanceof StarExpression && $this->function !== AggregateFunction::COUNT) {
			throw new InvalidArgumentException('Only COUNT may use a StarExpression operand.');
		}
	}

	public function getFunction(): AggregateFunction
	{
		return $this->function;
	}

	public function getExpression(): ValueExpressionInterface|StarExpression
	{
		return $this->expression;
	}

	public function rebind(SourceMap $sources): self
	{
		if ($this->expression instanceof StarExpression) {
			return $this;
		}

		$expression = $this->expression->rebind($sources);

		if ($expression === $this->expression) {
			return $this;
		}

		return new self($this->function, $expression);
	}

	public static function containsAggregateAtCurrentLevel(ValueExpressionInterface|StarExpression $expression): bool
	{
		if ($expression instanceof StarExpression) {
			return false;
		}

		if ($expression instanceof self) {
			return true;
		}

		if (! $expression instanceof ValueOperationExpression && ! $expression instanceof FunctionCallExpression) {
			return false;
		}

		foreach ($expression->getArguments() as $argument) {
			if (self::containsAggregateAtCurrentLevel($argument)) {
				return true;
			}
		}

		return false;
	}
}
