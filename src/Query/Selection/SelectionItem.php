<?php

declare(strict_types=1);

namespace ON\Data\Query\Selection;

use BackedEnum;
use LogicException;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\SelectionExpressionInterface;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\SourceMap;
use ON\Data\Query\Tag\QueryTags;
use ON\Data\Query\Tag\TaggableItemTrait;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\RepresentationNodeInterface;
use ON\Database\Query\Tag\TagSet;

final readonly class SelectionItem
{
	use TaggableItemTrait;

	private TagSet $tags;

	private ?string $selectionKey;

	private ?AliasKind $aliasKind;

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet|null $tags
	 * @param array<string, mixed> $meta
	 */
	public function __construct(
		private SelectionExpressionInterface|RepresentationNodeInterface $expression,
		BackedEnum|string|array|TagSet|null $tags = null,
		private array $meta = [],
		bool $resolved = false,
	) {
		$this->tags = $tags !== null
			? QueryTags::of($tags)
			: TagSet::of(SelectionTag::USER);

		$this->aliasKind = match (true) {
			! $expression instanceof AliasedExpression => null,
			! str_contains($expression->getAlias(), '.') => AliasKind::Label,
			$resolved => AliasKind::Group,
			default => AliasKind::Path,
		};

		try {
			$this->selectionKey = $expression instanceof RepresentationNodeInterface ? $expression->getPath() : $expression->getSelectionKey();
		} catch (LogicException) {
			$this->selectionKey = null;
		}
	}

	public function getExpression(): SelectionExpressionInterface|RepresentationNodeInterface
	{
		return $this->expression;
	}

	/** The scalar value independent of its output name, when this item has one. */
	public function getValueExpression(): ?ValueExpressionInterface
	{
		if ($this->expression instanceof AliasedExpression) {
			return $this->expression->getExpression();
		}

		return $this->expression instanceof ValueExpressionInterface ? $this->expression : null;
	}

	public function getFieldRef(): ?FieldRef
	{
		$value = $this->getValueExpression();

		return $value instanceof FieldRef ? $value : null;
	}

	/** An item value has no single meaning on the owner, including inside scalar operations. */
	public function assertSource(QuerySourceInterface $level): void
	{
		$value = $this->getValueExpression();
		if ($value !== null) {
			self::assertValueSource($value, $level);
		}
	}

	private static function assertValueSource(ValueExpressionInterface $value, QuerySourceInterface $level): void
	{
		if ($value instanceof FieldRef && $value->getSourceRelation() !== null && $value->getSource() !== $level) {
			throw UnsupportedQueryException::forReason('An exposed field must be selected on its own relation.');
		}
		foreach ($value->getScalarInputs() as $argument) {
			self::assertValueSource($argument, $level);
		}
	}

	public function getSelectionKey(): string
	{
		return $this->selectionKey ?? ($this->expression instanceof RepresentationNodeInterface ? $this->expression->getPath() : $this->expression->getSelectionKey());
	}

	public function getAlias(): ?string
	{
		return $this->expression instanceof AliasedExpression ? $this->expression->getAlias() : null;
	}

	public function getAliasKind(): ?AliasKind
	{
		return $this->aliasKind;
	}

	public function getSqlExpression(): ValueExpressionInterface|AliasedExpression|StarExpression
	{
		if ($this->expression instanceof ValueExpressionInterface || $this->expression instanceof AliasedExpression || $this->expression instanceof StarExpression) {
			return $this->expression;
		}

		throw UnsupportedQueryException::forReason("Selection '{$this->getSelectionKey()}' requires query preparation before SQL translation.");
	}

	public function rebind(SourceMap $sources): self
	{
		if (! $this->expression instanceof SelectionExpressionInterface) {
			return $this;
		}

		$expression = $this->expression->rebind($sources);
		if ($expression instanceof ValueExpressionInterface && $this->selectionKey !== null && $expression->getSelectionKey() !== $this->selectionKey) {
			return $this->withExpression($expression->as($this->selectionKey), resolved: true);
		}

		return $expression === $this->expression ? $this : $this->withExpression($expression);
	}

	public function matches(self $other): bool
	{
		$left = $this->expression;
		$right = $other->expression;

		return match (true) {
			$left instanceof AliasedExpression && $right instanceof AliasedExpression =>
				$this->aliasKind === $other->aliasKind
				&& $left->getAlias() === $right->getAlias()
				&& $left->getExpression() === $right->getExpression(),
			$left instanceof ComputedNode && $right instanceof ComputedNode => $left->sameBinding($right),
			$left instanceof ObjectNode && $right instanceof ObjectNode => $left->sameBinding($right),
			default => $left === $right,
		};
	}

	/** @internal Combine contributions to the same binding. */
	public function merge(self $other): self
	{
		$promote = $this->isDefault() && ! $other->isDefault();
		$current = $promote ? QueryTags::without($this->tags, SelectionTag::DEFAULT) : $this->tags;
		$tags = $current === null ? $other->tags : QueryTags::withAdded($current, $other->tags);
		$meta = array_merge($this->meta, $other->meta);
		if (! $promote && QueryTags::equals($tags, $this->tags) && $meta === $this->meta) {
			return $this;
		}

		return new self($promote ? $other->expression : $this->expression, $tags, $meta, resolved: $this->aliasKind === AliasKind::Group);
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
		return new self($this->expression, $tags, $this->meta, resolved: $this->aliasKind === AliasKind::Group);
	}

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 */
	public function withAddedTags(BackedEnum|string|array|TagSet $tags): self
	{
		return $this->withTags(QueryTags::withAdded($this->tags, $tags));
	}

	public function withoutTags(BackedEnum|string ...$patterns): ?self
	{
		$remaining = QueryTags::without($this->tags, ...$patterns);
		if ($remaining === null) {
			return null;
		}

		return QueryTags::equals($remaining, $this->tags) ? $this : $this->withTags($remaining);
	}

	public function withoutTagPrefix(BackedEnum|string ...$prefixes): ?self
	{
		$remaining = QueryTags::withoutPrefix($this->tags, ...$prefixes);
		if ($remaining === null) {
			return null;
		}

		return QueryTags::equals($remaining, $this->tags) ? $this : $this->withTags($remaining);
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	public function withMeta(array $meta): self
	{
		return new self($this->expression, $this->tags, $meta, resolved: $this->aliasKind === AliasKind::Group);
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	public function withAddedMeta(array $meta): self
	{
		return $this->withMeta(array_merge($this->meta, $meta));
	}

	public function withExpression(SelectionExpressionInterface|RepresentationNodeInterface $expression, ?bool $resolved = null): self
	{
		return new self($expression, $this->tags, $this->meta, $resolved ?? $this->aliasKind === AliasKind::Group);
	}
}
