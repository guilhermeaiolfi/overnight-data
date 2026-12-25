<?php

declare(strict_types=1);

namespace ON\Data\Query\Selection;

use BackedEnum;
use LogicException;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\DeferredRef;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\FunctionCallExpression;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Expression\ValueOperationExpression;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\SourceMap;
use ON\Data\Query\Tag\TaggableItemTrait;
use ON\Data\Query\Tag\TagSet;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\ObjectSelection;
use ON\Data\Schema\ProjectionSelection;

final readonly class SelectionItem
{
	use TaggableItemTrait;

	private TagSet $tags;

	private ?string $selectionKey;

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet|null $tags
	 * @param array<string, mixed> $meta
	 */
	public function __construct(
		private ValueExpressionInterface|AliasedExpression|StarExpression|ComputedNode|DeferredRef|ObjectSelection $expression,
		bool $default = false,
		BackedEnum|string|array|TagSet|null $tags = null,
		private array $meta = [],
	) {
		$this->tags = $tags !== null
			? TagSet::of($tags)
			: TagSet::of($default ? SelectionTag::DEFAULT : SelectionTag::USER);

		try {
			$this->selectionKey = $expression instanceof ProjectionSelection ? $expression->getPath() : $expression->getSelectionKey();
		} catch (LogicException) {
			$this->selectionKey = null;
		}
	}

	public function getExpression(): ValueExpressionInterface|AliasedExpression|StarExpression|ComputedNode|DeferredRef|ObjectSelection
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

	/** An item value has no single meaning on the owner, including inside scalar operations. */
	public function assertSource(QuerySourceInterface $level): void
	{
		$value = $this->expression instanceof AliasedExpression ? $this->expression->getExpression() : $this->expression;
		if ($value instanceof ValueExpressionInterface) {
			self::assertValueSource($value, $level);
		}
	}

	private static function assertValueSource(ValueExpressionInterface $value, QuerySourceInterface $level): void
	{
		if ($value instanceof FieldRef && $value->getSourceRelation() !== null && $value->getSource() !== $level) {
			throw UnsupportedQueryException::forReason('An exposed field must be selected on its own relation.');
		}
		if ($value instanceof ValueOperationExpression || $value instanceof FunctionCallExpression) {
			foreach ($value->getArguments() as $argument) {
				self::assertValueSource($argument, $level);
			}
		}
	}

	public function getSelectionKey(): string
	{
		return $this->selectionKey ?? ($this->expression instanceof ProjectionSelection ? $this->expression->getPath() : $this->expression->getSelectionKey());
	}

	public function getProjectedExpression(?SourceMap $sources = null): ValueExpressionInterface|AliasedExpression|StarExpression|ComputedNode|DeferredRef|ObjectSelection
	{
		$expression = $this->expression instanceof AliasedExpression
			? $this->expression->getExpression()
			: $this->expression;

		if ($expression instanceof ProjectionSelection) {
			return $expression;
		}

		if ($sources !== null) {
			$expression = $expression->rebind($sources);
		}

		if ($expression instanceof StarExpression || $expression instanceof DeferredRef) {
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
		return $this->hasTag(SelectionTag::DEFAULT);
	}

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 */
	public function withTags(BackedEnum|string|array|TagSet $tags): self
	{
		return new self($this->expression, tags: $tags, meta: $this->meta);
	}

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 */
	public function withAddedTags(BackedEnum|string|array|TagSet $tags): self
	{
		return new self($this->expression, tags: $this->tags->withAdded($tags), meta: $this->meta);
	}

	public function withoutTags(BackedEnum|string ...$patterns): ?self
	{
		$remaining = $this->tags->without(...$patterns);
		if ($remaining === null) {
			return null;
		}

		return $remaining->equals($this->tags) ? $this : new self($this->expression, tags: $remaining, meta: $this->meta);
	}

	public function withoutTagPrefix(BackedEnum|string ...$prefixes): ?self
	{
		$remaining = $this->tags->withoutPrefix(...$prefixes);
		if ($remaining === null) {
			return null;
		}

		return $remaining->equals($this->tags) ? $this : new self($this->expression, tags: $remaining, meta: $this->meta);
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	public function withMeta(array $meta): self
	{
		return new self($this->expression, tags: $this->tags, meta: $meta);
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	public function withAddedMeta(array $meta): self
	{
		return new self($this->expression, tags: $this->tags, meta: array_merge($this->meta, $meta));
	}

	public function withExpression(ValueExpressionInterface|AliasedExpression|StarExpression|ComputedNode|DeferredRef|ObjectSelection $expression): self
	{
		return new self($expression, tags: $this->tags, meta: $this->meta);
	}
}
