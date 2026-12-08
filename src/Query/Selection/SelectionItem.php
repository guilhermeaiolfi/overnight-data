<?php

declare(strict_types=1);

namespace ON\Data\Query\Selection;

use LogicException;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\SourceMap;

final readonly class SelectionItem
{
	private ?string $selectionKey;

	public function __construct(
		private ValueExpressionInterface|AliasedExpression|StarExpression $expression,
		private bool $default = false,
	) {
		try {
			$this->selectionKey = $expression->getSelectionKey();
		} catch (LogicException) {
			$this->selectionKey = null;
		}
	}

	public function getExpression(): ValueExpressionInterface|AliasedExpression|StarExpression
	{
		return $this->expression;
	}

	/**
	 * Underlying {@see FieldRef} when this selection is a field (optionally aliased).
	 */
	public function getFieldRef(): ?FieldRef
	{
		$expression = $this->expression instanceof AliasedExpression
			? $this->expression->getExpression()
			: $this->expression;

		return $expression instanceof FieldRef ? $expression : null;
	}

	public function getSelectionKey(): string
	{
		return $this->selectionKey ?? $this->expression->getSelectionKey();
	}

	public function getProjectedExpression(?SourceMap $sources = null): ValueExpressionInterface|AliasedExpression|StarExpression
	{
		$expression = $this->expression instanceof AliasedExpression
			? $this->expression->getExpression()
			: $this->expression;

		if ($sources !== null) {
			$expression = $expression->rebind($sources);
		}

		if ($expression instanceof StarExpression) {
			return $expression;
		}

		if ($this->expression instanceof AliasedExpression) {
			return $expression === $this->expression->getExpression()
				? $this->expression
				: $expression->as($this->getSelectionKey());
		}

		if ($this->selectionKey === null || $expression->getSelectionKey() === $this->selectionKey) {
			return $expression;
		}

		return $expression->as($this->selectionKey);
	}

	public function isDefault(): bool
	{
		return $this->default;
	}
}
