<?php

declare(strict_types=1);

namespace ON\Data\Query\Tag;

use BackedEnum;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\Condition\ConditionList;
use ON\Data\Query\Condition\ConditionTag;
use ON\Database\Query\Tag\TagSet;

trait ConditionTaggableTrait
{
	/**
	 * @var list<array{tags: TagSet, meta: array<string, mixed>}>
	 */
	private array $conditionTagStack = [];

	/**
	 * @return list<ConditionInterface>
	 */
	public function getConditions(): array
	{
		return $this->conditions->getAll();
	}

	public function getConditionList(): ConditionList
	{
		return $this->conditions;
	}

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 * @param callable(static): mixed $callback
	 * @param array<string, mixed> $meta
	 */
	public function withConditionTags(
		BackedEnum|string|array|TagSet $tags,
		callable $callback,
		array $meta = [],
	): static {
		$resolvedTags = QueryTags::of($tags);
		$resolvedMeta = $meta;

		if ($this->conditionTagStack !== []) {
			$parent = $this->conditionTagStack[array_key_last($this->conditionTagStack)];
			$resolvedTags = QueryTags::withAdded($parent['tags'], $resolvedTags);
			$resolvedMeta = array_merge($parent['meta'], $meta);
		}

		$this->conditionTagStack[] = [
			'tags' => $resolvedTags,
			'meta' => $resolvedMeta,
		];

		try {
			$callback($this);
		} finally {
			array_pop($this->conditionTagStack);
		}

		return $this;
	}

	public function withoutConditionTag(BackedEnum|string ...$patterns): static
	{
		$this->conditions->removeByTag(...$patterns);

		return $this;
	}

	public function withoutConditionPrefix(BackedEnum|string ...$prefixes): static
	{
		$this->conditions->removeByPrefix(...$prefixes);

		return $this;
	}

	public function hasConditionTag(BackedEnum|string $pattern): bool
	{
		return $this->conditions->hasTag($pattern);
	}

	public function hasConditionPrefix(BackedEnum|string $prefix): bool
	{
		return $this->conditions->hasPrefix($prefix);
	}

	/**
	 * @return array{0: TagSet, 1: array<string, mixed>}
	 */
	private function resolveActiveConditionContext(): array
	{
		if ($this->conditionTagStack !== []) {
			$frame = $this->conditionTagStack[array_key_last($this->conditionTagStack)];

			return [$frame['tags'], $frame['meta']];
		}

		return [TagSet::of(ConditionTag::USER), []];
	}
}
