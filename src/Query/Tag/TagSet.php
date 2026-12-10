<?php

declare(strict_types=1);

namespace ON\Data\Query\Tag;

use BackedEnum;
use InvalidArgumentException;

final readonly class TagSet
{
	/**
	 * @var non-empty-list<string>
	 */
	private array $tags;

	/**
	 * @param BackedEnum|string|list<BackedEnum|string> $tags
	 */
	public function __construct(BackedEnum|string|array $tags)
	{
		$input = is_array($tags) ? $tags : [$tags];
		$normalized = [];
		$seen = [];

		foreach ($input as $tag) {
			$value = self::normalizeTag($tag);
			if (! isset($seen[$value])) {
				$seen[$value] = true;
				$normalized[] = $value;
			}
		}

		if ($normalized === []) {
			throw new InvalidArgumentException('A TagSet requires at least one tag.');
		}

		$this->tags = $normalized;
	}

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|self $tags
	 */
	public static function of(BackedEnum|string|array|self $tags): self
	{
		return $tags instanceof self ? $tags : new self($tags);
	}

	public static function normalizeTag(BackedEnum|string $tag): string
	{
		$value = trim($tag instanceof BackedEnum ? (string) $tag->value : $tag);

		if ($value === '') {
			throw new InvalidArgumentException('Tags must be non-empty strings.');
		}

		if (str_contains($value, '*')) {
			throw new InvalidArgumentException(sprintf('Stored tag "%s" cannot contain wildcard "*".', $value));
		}

		if (str_starts_with($value, '.') || str_ends_with($value, '.') || str_contains($value, '..')) {
			throw new InvalidArgumentException(sprintf('Tag "%s" contains invalid empty dot segments.', $value));
		}

		return $value;
	}

	public static function normalizePattern(BackedEnum|string $pattern): string
	{
		$value = trim($pattern instanceof BackedEnum ? (string) $pattern->value : $pattern);

		if ($value === '') {
			throw new InvalidArgumentException('Tag pattern cannot be empty.');
		}

		return $value;
	}

	public static function matchesPattern(string $tag, string $pattern): bool
	{
		if (! str_contains($pattern, '*')) {
			return $tag === $pattern;
		}

		$parts = explode('*', $pattern);
		$escaped = array_map(
			static fn (string $part): string => preg_quote($part, '/'),
			$parts,
		);
		$regex = '/^' . implode('.*', $escaped) . '$/sD';

		return preg_match($regex, $tag) === 1;
	}

	public static function matchesPrefix(string $tag, string $prefix): bool
	{
		$normalizedPrefix = self::normalizeTag($prefix);

		return $tag === $normalizedPrefix || str_starts_with($tag, $normalizedPrefix . '.');
	}

	/**
	 * @return non-empty-list<string>
	 */
	public function all(): array
	{
		return $this->tags;
	}

	public function has(BackedEnum|string $pattern): bool
	{
		$normalized = self::normalizePattern($pattern);

		foreach ($this->tags as $tag) {
			if (self::matchesPattern($tag, $normalized)) {
				return true;
			}
		}

		return false;
	}

	public function hasAny(BackedEnum|string ...$patterns): bool
	{
		foreach ($patterns as $pattern) {
			if ($this->has($pattern)) {
				return true;
			}
		}

		return false;
	}

	public function hasAll(BackedEnum|string ...$patterns): bool
	{
		foreach ($patterns as $pattern) {
			if (! $this->has($pattern)) {
				return false;
			}
		}

		return true;
	}

	public function hasPrefix(BackedEnum|string $prefix): bool
	{
		$normalizedPrefix = self::normalizeTag($prefix);

		foreach ($this->tags as $tag) {
			if ($tag === $normalizedPrefix || str_starts_with($tag, $normalizedPrefix . '.')) {
				return true;
			}
		}

		return false;
	}

	public function hasAnyPrefix(BackedEnum|string ...$prefixes): bool
	{
		foreach ($prefixes as $prefix) {
			if ($this->hasPrefix($prefix)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|self $tags
	 */
	public function withAdded(BackedEnum|string|array|self $tags): self
	{
		$addition = self::of($tags);

		return new self(array_merge($this->tags, $addition->tags));
	}

	public function without(BackedEnum|string ...$patterns): ?self
	{
		if ($patterns === []) {
			return $this;
		}

		$normalized = array_map(self::normalizePattern(...), $patterns);
		$remaining = [];

		foreach ($this->tags as $tag) {
			$matched = false;
			foreach ($normalized as $pattern) {
				if (self::matchesPattern($tag, $pattern)) {
					$matched = true;

					break;
				}
			}

			if (! $matched) {
				$remaining[] = $tag;
			}
		}

		return $remaining === [] ? null : new self($remaining);
	}

	public function withoutPrefix(BackedEnum|string ...$prefixes): ?self
	{
		if ($prefixes === []) {
			return $this;
		}

		$normalizedPrefixes = array_map(self::normalizeTag(...), $prefixes);
		$remaining = [];

		foreach ($this->tags as $tag) {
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

		return $remaining === [] ? null : new self($remaining);
	}

	public function equals(self $other): bool
	{
		return $this->tags === $other->tags;
	}
}
