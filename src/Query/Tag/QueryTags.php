<?php

declare(strict_types=1);

namespace ON\Data\Query\Tag;

use BackedEnum;
use InvalidArgumentException;
use ON\Database\Query\Tag\TagSet;

/**
 * Validates logical tag segments and provides immutable transformations over {@see TagSet}.
 * TagSet owns exact, wildcard and prefix matching.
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
		return self::hasPrefix(TagSet::of($tag), $prefix);
	}

	public static function hasPrefix(TagSet $set, BackedEnum|string $prefix): bool
	{
		return $set->hasPrefix(self::normalizeTag($prefix));
	}

	public static function hasAnyPrefix(TagSet $set, BackedEnum|string ...$prefixes): bool
	{
		return $set->hasAnyPrefix(...array_map(self::normalizeTag(...), $prefixes));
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
		if ($patterns === []) {
			return $set;
		}
		$patterns = array_map(TagSet::normalizePattern(...), $patterns);

		return self::excluding($set, static function (string $tag) use ($patterns): bool {
			foreach ($patterns as $pattern) {
				if (TagSet::matchesPattern($tag, $pattern)) {
					return true;
				}
			}

			return false;
		});
	}

	public static function withoutPrefix(TagSet $set, BackedEnum|string ...$prefixes): ?TagSet
	{
		$prefixes = array_map(self::normalizeTag(...), $prefixes);
		if (! $set->hasAnyPrefix(...$prefixes)) {
			return $set;
		}
		if (count($set->all()) === 1) {
			return null;
		}

		// TagSet exposes prefix matching only on sets. Reuse each singleton across all prefixes.
		return self::excluding($set, static fn (string $tag): bool => TagSet::of($tag)->hasAnyPrefix(...$prefixes));
	}

	/** @param callable(string): bool $matches */
	private static function excluding(TagSet $set, callable $matches): ?TagSet
	{
		$existing = $set->all();
		$remaining = [];
		foreach ($existing as $tag) {
			if (! $matches($tag)) {
				$remaining[] = $tag;
			}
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
