<?php

declare(strict_types=1);

namespace ON\Data\Query\Expression;

use InvalidArgumentException;
use ON\Data\Query\SourceMap;

final readonly class AliasedExpression implements SelectionExpressionInterface
{
	private string $alias;

	public function __construct(
		private ValueExpressionInterface $expression,
		string $alias,
	) {
		$this->alias = trim($alias);

		if ($this->alias === '') {
			throw new InvalidArgumentException('Query expression aliases cannot be empty.');
		}
	}

	public function getExpression(): ValueExpressionInterface
	{
		return $this->expression;
	}

	public function getAlias(): string
	{
		return $this->alias;
	}

	public function getSelectionKey(): string
	{
		return $this->alias;
	}

	public function rebind(SourceMap $sources): self
	{
		$expression = $this->expression->rebind($sources);

		return $expression === $this->expression ? $this : new self($expression, $this->alias);
	}
}
