<?php

declare(strict_types=1);

namespace ON\Data\Query\Tag;

use BackedEnum;
use ON\Data\Query\Selection\SelectionTag;
use ON\Database\Query\Tag\TagSet;

trait SelectionTaggableTrait
{
	/**
	 * @var list<array{tags: TagSet, meta: array<string, mixed>}>
	 */
	private array $selectionTagStack = [];

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 * @param callable(static): mixed $callback
	 * @param array<string, mixed> $meta
	 */
	public function withSelectionTags(
		BackedEnum|string|array|TagSet $tags,
		callable $callback,
		array $meta = [],
	): static {
		$resolvedTags = QueryTags::of($tags);
		$resolvedMeta = $meta;

		if ($this->selectionTagStack !== []) {
			$parent = $this->selectionTagStack[array_key_last($this->selectionTagStack)];
			$resolvedTags = QueryTags::withAdded($parent['tags'], $resolvedTags);
			$resolvedMeta = array_merge($parent['meta'], $meta);
		}

		$this->selectionTagStack[] = [
			'tags' => $resolvedTags,
			'meta' => $resolvedMeta,
		];

		try {
			$callback($this);
		} finally {
			array_pop($this->selectionTagStack);
		}

		return $this;
	}

	public function withoutSelectionTag(BackedEnum|string ...$patterns): static
	{
		$this->selections->removeByTag(...$patterns);

		return $this;
	}

	public function withoutSelectionPrefix(BackedEnum|string ...$prefixes): static
	{
		$this->selections->removeByPrefix(...$prefixes);

		return $this;
	}

	public function hasSelectionTag(BackedEnum|string $pattern): bool
	{
		return $this->selections->hasTag($pattern);
	}

	public function hasSelectionPrefix(BackedEnum|string $prefix): bool
	{
		return $this->selections->hasPrefix($prefix);
	}

	private function hasActiveSelectionTags(): bool
	{
		return $this->selectionTagStack !== [];
	}

	/**
	 * @return array{0: TagSet, 1: array<string, mixed>}
	 */
	private function resolveActiveSelectionContext(): array
	{
		if ($this->selectionTagStack !== []) {
			$frame = $this->selectionTagStack[array_key_last($this->selectionTagStack)];

			return [$frame['tags'], $frame['meta']];
		}

		return [TagSet::of(SelectionTag::USER), []];
	}
}
