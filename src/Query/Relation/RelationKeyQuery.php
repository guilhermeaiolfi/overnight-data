<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use InvalidArgumentException;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Join;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;

final class RelationKeyQuery
{
	public static function addJoinConditions(
		RelationKeyPairing $pairing,
		Join $join,
		QuerySourceInterface $leftSource,
	): void {
		foreach ($pairing->getPairs() as $pair) {
			$join->on(
				x()->eq(self::leftField($leftSource, $pair['left']), $join->field($pair['right'])),
			);
		}
	}

	private static function leftField(QuerySourceInterface $leftSource, string $name): ValueExpressionInterface
	{
		return $leftSource->field($name);
	}

	/**
	 * Correlate a right/child query source to a left/parent source for every key pair.
	 *
	 * Each pair becomes: right.field(rightKey) = left.field(leftKey).
	 */
	public static function correlateRightToLeft(
		RelationKeyPairing $pairing,
		SelectQuery $query,
		QuerySourceInterface $rightSource,
		QuerySourceInterface $leftSource,
	): void {
		foreach ($pairing->getPairs() as $pair) {
			$query->where(
				x()->eq(
					$rightSource->field($pair['right']),
					$leftSource->field($pair['left']),
				),
			);
		}
	}

	/**
	 * @param list<scalar|array<string, mixed>> $references
	 */
	public static function filterRightByLeftReferences(
		RelationKeyPairing $pairing,
		SelectQuery $query,
		QuerySourceInterface $rightSource,
		array $references,
	): void {
		$condition = self::referencesCondition($pairing, $rightSource, $references);

		if ($condition === null) {
			$query->getConditionList()->removeByTag(ConditionTag::CORRELATION);

			return;
		}

		$query->getConditionList()->replaceByTag(ConditionTag::CORRELATION, $condition);
	}

	/**
	 * @param list<scalar|array<string, mixed>> $references
	 */
	public static function referencesCondition(
		RelationKeyPairing $pairing,
		QuerySourceInterface $rightSource,
		array $references,
	): ?ConditionInterface {
		if ($references === []) {
			return null;
		}

		if (! $pairing->isComposite()) {
			$rightFields = $pairing->getRightFields();

			return x()->in(
				$rightSource->field($rightFields[0]),
				array_map(
					fn (mixed $reference): mixed => self::singleReferenceValue($pairing, $reference),
					$references,
				),
			);
		}

		$predicates = [];

		foreach ($references as $values) {
			if (! is_array($values)) {
				throw new InvalidArgumentException(sprintf(
					'Composite relation key requires an associative array of reference values for "%s".',
					implode(', ', $pairing->getLeftFields()),
				));
			}

			$comparisons = [];

			foreach ($pairing->getPairs() as $pair) {
				$leftField = $pair['left'];
				if (! array_key_exists($leftField, $values)) {
					throw new InvalidArgumentException(sprintf(
						'Reference row is missing left field "%s".',
						$leftField,
					));
				}

				$comparisons[] = x()->eq(
					$rightSource->field($pair['right']),
					$values[$leftField],
				);
			}

			$predicates[] = x()->and(...$comparisons);
		}

		return x()->or(...$predicates);
	}

	private static function singleReferenceValue(RelationKeyPairing $pairing, mixed $reference): mixed
	{
		$leftField = $pairing->getLeftFields()[0];

		if (is_scalar($reference)) {
			return $reference;
		}

		if (is_array($reference)) {
			if (! array_key_exists($leftField, $reference)) {
				throw new InvalidArgumentException(sprintf(
					'Reference row is missing left field "%s".',
					$leftField,
				));
			}

			return $reference[$leftField];
		}

		throw new InvalidArgumentException(sprintf(
			'Reference for left field "%s" must be a scalar or associative array.',
			$leftField,
		));
	}
}
