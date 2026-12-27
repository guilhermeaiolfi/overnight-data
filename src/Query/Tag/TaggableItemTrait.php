<?php

declare(strict_types=1);

namespace ON\Data\Query\Tag;

use BackedEnum;
use ON\Database\Query\Tag\TagSet;

trait TaggableItemTrait
{
	public function getTagSet(): TagSet
	{
		return $this->tags;
	}

	/**
	 * @return list<string>
	 */
	public function getTags(): array
	{
		return $this->tags->all();
	}

	public function hasTag(BackedEnum|string $pattern): bool
	{
		return $this->tags->hasTag($pattern);
	}

	public function hasAnyTag(BackedEnum|string ...$patterns): bool
	{
		return $this->tags->hasAnyTag(...$patterns);
	}

	public function hasAllTags(BackedEnum|string ...$patterns): bool
	{
		return $this->tags->hasAllTags(...$patterns);
	}

	public function hasTagPrefix(BackedEnum|string $prefix): bool
	{
		return QueryTags::hasPrefix($this->tags, $prefix);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getMeta(): array
	{
		return $this->meta;
	}

	public function hasMeta(string $key): bool
	{
		return array_key_exists($key, $this->meta);
	}

	public function getMetaValue(string $key, mixed $default = null): mixed
	{
		return array_key_exists($key, $this->meta) ? $this->meta[$key] : $default;
	}
}
