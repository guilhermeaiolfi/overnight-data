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
		if ($tags instanceof TagSet) {
			foreach ($tags->all() as $tag) {
				self::assertValidSegments($tag);
			}

			return $tags;
		}

		$input = is_array($tags) ? $tags : [$tags];
		$normalized = [];

		foreach ($input as $tag) {
			$normalized[] = self::normalizeTag($tag);
		}

		return TagSet::of($normalized);
	}

	public static function normalizeTag(BackedEnum|string $tag): string
	{
		$value = TagSet::normalizeTag($tag);
		self::assertValidSegments($value);

		return $value;
	}

	public static function matchesPrefix(string $tag, BackedEnum|string $prefix): bool
	{
		$normalizedPrefix = self::normalizeTag($prefix);

		return $tag === $normalizedPrefix || str_starts_with($tag, $normalizedPrefix . '.');
	}

	public static function hasPrefix(TagSet $set, BackedEnum|string $prefix): bool
	{
		$normalizedPrefix = self::normalizeTag($prefix);

		foreach ($set->all() as $tag) {
			if ($tag === $normalizedPrefix || str_starts_with($tag, $normalizedPrefix . '.')) {
				return true;
			}
		}

		return false;
	}

	public static function hasAnyPrefix(TagSet $set, BackedEnum|string ...$prefixes): bool
	{
		if ($prefixes === []) {
			return false;
		}

		$normalizedPrefixes = array_map(self::normalizeTag(...), $prefixes);

		foreach ($set->all() as $tag) {
			foreach ($normalizedPrefixes as $prefix) {
				if ($tag === $prefix || str_starts_with($tag, $prefix . '.')) {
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
		$base = self::of($set);
		$addition = self::of($tags);
		$existing = $base->all();
		$merged = $existing;

		foreach ($addition->all() as $tag) {
			if (! in_array($tag, $existing, true)) {
				$merged[] = $tag;
			}
		}

		return count($merged) === count($existing) ? $base : TagSet::of($merged);
	}

	public static function without(TagSet $set, BackedEnum|string ...$patterns): ?TagSet
	{
		if ($patterns === []) {
			return $set;
		}

		$normalized = array_map(TagSet::normalizePattern(...), $patterns);
		$existing = $set->all();
		$remaining = [];

		foreach ($existing as $tag) {
			$matched = false;
			foreach ($normalized as $pattern) {
				if (TagSet::matchesPattern($tag, $pattern)) {
					$matched = true;

					break;
				}
			}

			if (! $matched) {
				$remaining[] = $tag;
			}
		}

		if ($remaining === []) {
			return null;
		}

		return count($remaining) === count($existing) ? $set : TagSet::of($remaining);
	}

	public static function withoutPrefix(TagSet $set, BackedEnum|string ...$prefixes): ?TagSet
	{
		if ($prefixes === []) {
			return $set;
		}

		$normalizedPrefixes = array_map(self::normalizeTag(...), $prefixes);
		$existing = $set->all();
		$remaining = [];

		foreach ($existing as $tag) {
			$matched = false;
			foreach ($normalizedPrefixes as $prefix) {
				if ($tag === $prefix || str_starts_with($tag, $prefix . '.')) {
					$matched = true;

					break;
				}
			}

			if (! $matched) {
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
