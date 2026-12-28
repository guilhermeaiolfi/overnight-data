<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function array_combine;
use function array_key_exists;
use Closure;
use function count;
use function implode;
use function is_object;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\ReferenceSide;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Schema\RelationLoadKnowledge;
use RuntimeException;

/** Compare canonical field values before storage conversion. */
function fieldValuesEqual(mixed $left, mixed $right): bool
{
	return $left === $right || (is_object($left) && is_object($right) && $left == $right);
}

/**
 * @param list<string> $columns
 * @param array<string, mixed> $fields
 * @return list<int|string>|null
 */
function extractKeyTuple(array $columns, array $fields): ?array
{
	$tuple = [];
	foreach ($columns as $column) {
		$value = $fields[$column] ?? null;
		if (! is_int($value) && ! is_string($value)) {
			return null;
		}
		$tuple[] = $value;
	}

	return $tuple;
}

/** @param list<string> $columns */
function specKey(array $columns): string
{
	return implode("\0", $columns);
}

/**
 * Follow one structural relation link using caller-supplied confirmed or effective lookups.
 *
 * @param array<string, mixed> $sourceFields
 * @param Closure(CollectionInterface, list<string>, list<int|string>): ?Record $findUnique
 * @param Closure(CollectionInterface, list<string>, list<int|string>): array{members: list<Record>, coverage: RelationLoadKnowledge} $findSlice
 * @return array{members: list<Record>, coverage: RelationLoadKnowledge}
 */
function followLink(
	Record $source,
	RelationSchema $link,
	array $sourceFields,
	Closure $findUnique,
	Closure $findSlice,
): array {
	if ($source->collection !== $link->source) {
		throw new LogicException('Cannot follow a link from another collection.');
	}

	$left = $link->keys->getLeftFields();
	$right = $link->keys->getRightFields();
	$tuple = extractKeyTuple($left, $sourceFields);
	if ($tuple === null) {
		$knownNull = false;
		foreach ($left as $field) {
			if (! array_key_exists($field, $sourceFields)) {
				return ['members' => [], 'coverage' => RelationLoadKnowledge::Unknown];
			}
			$knownNull = $knownNull || $sourceFields[$field] === null;
		}

		return ['members' => [], 'coverage' => $knownNull && $link->referenceSide === ReferenceSide::SOURCE
			? RelationLoadKnowledge::Full
			: RelationLoadKnowledge::Unknown];
	}

	if ($link->referenceSide === ReferenceSide::SOURCE && $link->cardinality->isSingle()) {
		$values = null;
		foreach ($link->target->getUniqueKeys() as $key) {
			if (count($key) !== count($right)) {
				continue;
			}
			$ordered = $tuple;
			if ($right !== $key) {
				$values ??= array_combine($right, $tuple);
				$ordered = extractKeyTuple($key, $values);
				if ($ordered === null) {
					continue;
				}
			}
			$target = $findUnique($link->target, $key, $ordered);

			return $target === null
				? ['members' => [], 'coverage' => RelationLoadKnowledge::Partial]
				: ['members' => [$target], 'coverage' => RelationLoadKnowledge::Full];
		}
	}

	$slice = $findSlice($link->target, $right, $tuple);
	if ($link->cardinality->isSingle() && count($slice['members']) > 1) {
		throw new RuntimeException("Singular link from '{$link->source->getName()}' to '{$link->target->getName()}' has more than one target.");
	}

	return $slice;
}
