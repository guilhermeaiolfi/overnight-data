<?php

declare(strict_types=1);

namespace ON\Data\Query\Expression;

use ON\Data\Query\Sort\Sort;
use ON\Data\Query\SourceMap;

interface ValueExpressionInterface
{
	/** @return list<ValueExpressionInterface> */
	public function getScalarInputs(): array;

	public function getSelectionKey(): string;

	public function rebind(SourceMap $sources): self;

	public function as(string $alias): AliasedExpression;

	public function asc(): Sort;

	public function desc(): Sort;
}
