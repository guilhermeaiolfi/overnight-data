<?php

declare(strict_types=1);

namespace ON\Data\ORM\Support;

use function array_is_list;
use BackedEnum;
use function count;
use function get_debug_type;
use InvalidArgumentException;
use function is_array;
use function is_string;
use ON\Data\Query\Condition\ConditionInterface as LogicalConditionInterface;
use ON\Data\Query\Tag\TagSet as LogicalTagSet;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Tag\TagSet;
use function sprintf;

/**
 * Parser único e sem mutação para where(...):
 * - where($cond)
 * - where($a, $b)
 * - where($a, $b, 'tenant') / where($a, $b, ConditionTag::POLICY) / where($a, $b, ['policy', 'tenant']) / where($a, $b, $tagSet)
 * - where($a, $b, tag: 'tenant') (e demais formas de tag em named argument)
 *
 * Reutiliza ON\Database\Query\Condition\ConditionInterface e ON\Database\Query\Tag\TagSet como padrão;
 * parseLogical() suporta a fronteira explícita de BulkBuilder sobre ON\Data\Query\SelectQuery.
 */
final class WhereArguments
{
	/**
	 * @param array<int|string, mixed> $args
	 * @return array{conditions: non-empty-list<ConditionInterface>, tags: ?TagSet}
	 */
	public static function parse(array $args, string $caller): array
	{
		/** @var array{conditions: non-empty-list<ConditionInterface>, tags: ?TagSet} $parsed */
		$parsed = self::parseWithClass($args, $caller, ConditionInterface::class);

		return $parsed;
	}

	/**
	 * Fronteira explícita para condições de ON\Data\Query\SelectQuery (ex.: BulkBuilder com SelectQuery).
	 *
	 * @param array<int|string, mixed> $args
	 * @return array{conditions: non-empty-list<LogicalConditionInterface>, tags: ?TagSet}
	 */
	public static function parseLogical(array $args, string $caller): array
	{
		/** @var array{conditions: non-empty-list<LogicalConditionInterface>, tags: ?TagSet} $parsed */
		$parsed = self::parseWithClass($args, $caller, LogicalConditionInterface::class);

		return $parsed;
	}

	/**
	 * @template T of object
	 * @param array<int|string, mixed> $args
	 * @param class-string<T> $conditionClass
	 * @return array{conditions: non-empty-list<T>, tags: ?TagSet}
	 */
	private static function parseWithClass(array $args, string $caller, string $conditionClass): array
	{
		if ($args === []) {
			throw new InvalidArgumentException("{$caller}() requires at least one condition.");
		}

		$hasNamedTag = false;
		$rawNamedTag = null;
		$positional = [];

		foreach ($args as $key => $value) {
			if (is_string($key)) {
				if ($key !== 'tag') {
					throw new InvalidArgumentException(
						sprintf("%s() received unknown named argument '%s' (only 'tag' is supported).", $caller, $key),
					);
				}
				$hasNamedTag = true;
				$rawNamedTag = $value;

				continue;
			}
			$positional[] = $value;
		}

		if ($positional === []) {
			throw new InvalidArgumentException("{$caller}() requires at least one condition.");
		}

		$tagSet = null;
		if ($hasNamedTag) {
			$tagSet = self::normalizeTag($rawNamedTag, $caller);
		}

		$lastIndex = count($positional) - 1;
		$conditions = [];

		foreach ($positional as $idx => $item) {
			if ($item instanceof $conditionClass) {
				$conditions[] = $item;

				continue;
			}

			if ($idx !== $lastIndex) {
				throw new InvalidArgumentException(
					sprintf(
						'%s() expects ConditionInterface before the final tag argument (got %s at position %d).',
						$caller,
						get_debug_type($item),
						$idx + 1,
					),
				);
			}

			if ($hasNamedTag) {
				throw new InvalidArgumentException(
					sprintf('%s() cannot receive both a positional tag and the named tag: argument.', $caller),
				);
			}

			$tagSet = self::normalizeTag($item, $caller);
		}

		if ($conditions === []) {
			throw new InvalidArgumentException("{$caller}() requires at least one condition.");
		}

		return [
			'conditions' => $conditions,
			'tags' => $tagSet,
		];
	}

	private static function normalizeTag(mixed $raw, string $caller): TagSet
	{
		if ($raw instanceof TagSet) {
			return $raw;
		}
		if ($raw instanceof LogicalTagSet) {
			return TagSet::of($raw->all());
		}
		if ($raw instanceof BackedEnum || is_string($raw)) {
			return TagSet::of($raw);
		}
		if (is_array($raw)) {
			if ($raw === [] || ! array_is_list($raw)) {
				throw new InvalidArgumentException("{$caller}() tag array must be a non-empty list of strings or BackedEnums.");
			}
			$list = [];
			foreach ($raw as $entry) {
				if (! $entry instanceof BackedEnum && ! is_string($entry)) {
					throw new InvalidArgumentException(
						sprintf('%s() tag list entries must be string or BackedEnum (got %s).', $caller, get_debug_type($entry)),
					);
				}
				$list[] = $entry;
			}

			return TagSet::of($list);
		}

		throw new InvalidArgumentException(
			sprintf('%s() expects ConditionInterface or final tag (string|BackedEnum|list|TagSet), got %s.', $caller, get_debug_type($raw)),
		);
	}
}
