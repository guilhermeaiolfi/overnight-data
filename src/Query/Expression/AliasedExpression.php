<?php

declare(strict_types=1);

namespace ON\Data\Query\Expression;

use InvalidArgumentException;
use ON\Data\Query\SourceMap;

final class AliasedExpression
{
	private string $alias;
	private AliasKind $kind;

	/** @internal A resolved output path cannot be routed again when a query is reopened. */
	public static function resolved(ValueExpressionInterface $expression, string $path): self
	{
		$item = new self($expression, $path);
		if ($item->kind === AliasKind::Path) {
			$item->kind = AliasKind::Group;
		}

		return $item;
	}

	/** @internal */
	public function kind(): AliasKind
	{
		return $this->kind;
	}

	public function isPath(): bool
	{
		return $this->kind !== AliasKind::Label;
	}

	public function __construct(
		private readonly ValueExpressionInterface $expression,
		string $alias,
	) {
		$this->alias = trim($alias);
		$this->kind = str_contains($this->alias, '.') ? AliasKind::Path : AliasKind::Label;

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

		if ($expression === $this->expression) {
			return $this;
		}

		$item = new self($expression, $this->alias);
		$item->kind = $this->kind;

		return $item;
	}
}
