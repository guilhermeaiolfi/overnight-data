<?php

declare(strict_types=1);

namespace ON\Data\Query\Condition;

use BackedEnum;
use ON\Data\Query\Tag\TaggableItemTrait;
use ON\Data\Query\Tag\TagSet;

final readonly class ConditionItem
{
	use TaggableItemTrait;

	private TagSet $tags;

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 * @param array<string, mixed> $meta
	 */
	public function __construct(
		private ConditionInterface $condition,
		BackedEnum|string|array|TagSet $tags = ConditionTag::USER,
		private array $meta = [],
	) {
		$this->tags = TagSet::of($tags);
	}

	public function getCondition(): ConditionInterface
	{
		return $this->condition;
	}

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 */
	public function withTags(BackedEnum|string|array|TagSet $tags): self
	{
		return new self($this->condition, $tags, $this->meta);
	}

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 */
	public function withAddedTags(BackedEnum|string|array|TagSet $tags): self
	{
		return new self($this->condition, $this->tags->withAdded($tags), $this->meta);
	}

	public function withoutTags(BackedEnum|string ...$patterns): ?self
	{
		$remaining = $this->tags->without(...$patterns);
		if ($remaining === null) {
			return null;
		}

		return $remaining->equals($this->tags) ? $this : new self($this->condition, $remaining, $this->meta);
	}

	public function withoutTagPrefix(BackedEnum|string ...$prefixes): ?self
	{
		$remaining = $this->tags->withoutPrefix(...$prefixes);
		if ($remaining === null) {
			return null;
		}

		return $remaining->equals($this->tags) ? $this : new self($this->condition, $remaining, $this->meta);
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	public function withMeta(array $meta): self
	{
		return new self($this->condition, $this->tags, $meta);
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	public function withAddedMeta(array $meta): self
	{
		return new self($this->condition, $this->tags, array_merge($this->meta, $meta));
	}

	public function withCondition(ConditionInterface $condition): self
	{
		return new self($condition, $this->tags, $this->meta);
	}
}
