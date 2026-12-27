<?php

declare(strict_types=1);

namespace ON\Data\Query\Tag;

use BackedEnum;
use InvalidArgumentException;
use ON\Database\Query\Tag\TagSet;

/**
 * Stateless logical-query tag rules and immutable operations over {@see TagSet}.
 *
 * Enforces non-empty dot-separated segments, dot-only prefix boundaries, and provides
 * immutable set transformations not defined on {@see TagSet}.
 */
final class QueryTags
{
	private function __construct()
	{
	}

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 */
	public static function of(BackedEnum|string|array|TagSet $tags): TagSet
	{
		$set = TagSet::of($tags);
		foreach ($set->all() as $tag) {
			self::assertValidSegments($tag);
		}

		return $set;
	}

	public static function normalizeTag(BackedEnum|string $tag): string
	{
		$value = TagSet::normalizeTag($tag);
		self::assertValidSegments($value);

		return $value;
	}

	public static function matchesPrefix(string $tag, BackedEnum|string $prefix): bool
	{
		return self::underPrefix($tag, self::normalizeTag($prefix));
	}

	private static function underPrefix(string $tag, string $prefix): bool
	{
		return $tag === $prefix || str_starts_with($tag, $prefix . '.');
	}

	public static function hasPrefix(TagSet $set, BackedEnum|string $prefix): bool
	{
		return self::hasAnyPrefix($set, $prefix);
	}

	public static function hasAnyPrefix(TagSet $set, BackedEnum|string ...$prefixes): bool
	{
		if ($prefixes === []) {
			return false;
		}

		$normalizedPrefixes = array_map(self::normalizeTag(...), $prefixes);

		foreach ($set->all() as $tag) {
			foreach ($normalizedPrefixes as $prefix) {
				if (self::underPrefix($tag, $prefix)) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 */
	public static function withAdded(TagSet $set, BackedEnum|string|array|TagSet $tags): TagSet
	{
		$existing = self::of($set)->all();
		$added = array_diff(self::of($tags)->all(), $existing);

		return $added === [] ? $set : TagSet::of([...$existing, ...$added]);
	}

	public static function without(TagSet $set, BackedEnum|string ...$patterns): ?TagSet
	{
		return self::excluding($set, array_map(TagSet::normalizePattern(...), $patterns), TagSet::matchesPattern(...));
	}

	public static function withoutPrefix(TagSet $set, BackedEnum|string ...$prefixes): ?TagSet
	{
		return self::excluding($set, array_map(self::normalizeTag(...), $prefixes), self::underPrefix(...));
	}

	/**
	 * @param list<string> $patterns
	 * @param callable(string, string): bool $matches
	 */
	private static function excluding(TagSet $set, array $patterns, callable $matches): ?TagSet
	{
		if ($patterns === []) {
			return $set;
		}

		$existing = $set->all();
		$remaining = [];
		foreach ($existing as $tag) {
			foreach ($patterns as $pattern) {
				if ($matches($tag, $pattern)) {
					continue 2;
				}
			}
			$remaining[] = $tag;
		}

		if ($remaining === []) {
			return null;
		}

		return count($remaining) === count($existing) ? $set : TagSet::of($remaining);
	}

	public static function equals(TagSet $left, TagSet $right): bool
	{
		return $left->all() === $right->all();
	}

	private static function assertValidSegments(string $tag): void
	{
		if (str_starts_with($tag, '.') || str_ends_with($tag, '.') || str_contains($tag, '..')) {
			throw new InvalidArgumentException(sprintf('Tag "%s" contains invalid empty dot segments.', $tag));
		}
	}
}
