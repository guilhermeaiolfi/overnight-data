<?php

declare(strict_types=1);

namespace ON\Data\Query;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\Expression\FunctionCallExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Expression\ValueOperationExpression;
use ON\Data\Query\Expression\WindowFunctionExpression;
use ON\Data\Schema\RepresentationSchema;

/**
 * @param null|callable(SelectQuery): mixed $build
 */
function query(CollectionInterface|SelectQuery|DerivedSelectQuery|RepresentationSchema $source, ?callable $build = null): SelectQuery
{
	$query = match (true) {
		$source instanceof SelectQuery && $build !== null => $source,
		$source instanceof RepresentationSchema => SelectQuery::fromSchema($source),
		$source instanceof DerivedSelectQuery => new SelectQuery($source),
		$source instanceof SelectQuery => throw new InvalidArgumentException(
			'SelectQuery sources must be wrapped with as() before query($source).',
		),
		default => new SelectQuery($source),
	};

	if ($build !== null) {
		$build($query);
	}

	return $query;
}

/**
 * @internal Inputs evaluated at the same row level. Aggregates and subqueries
 * establish their own input scope.
 * @return list<ValueExpressionInterface>
 */
function scalarInputs(ValueExpressionInterface $value): array
{
	if ($value instanceof ValueOperationExpression || $value instanceof FunctionCallExpression) {
		return $value->getArguments();
	}
	if ($value instanceof WindowFunctionExpression && ($window = $value->getWindow()) !== null) {
		$inputs = $window->getPartitionBy();
		foreach ($window->getOrderings() as $sort) {
			$inputs[] = $sort->getExpression();
		}

		return $inputs;
	}

	return [];
}

function x(): ExpressionFactory
{
	static $factory;

	return $factory ??= new ExpressionFactory();
}
