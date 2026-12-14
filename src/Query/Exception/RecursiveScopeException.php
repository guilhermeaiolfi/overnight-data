<?php

declare(strict_types=1);

namespace ON\Data\Query\Exception;

use LogicException;

final class RecursiveScopeException extends LogicException
{
	/**
	 * @param non-empty-list<string> $chain
	 */
	public static function forCycle(string $collection, string $scope, array $chain): self
	{
		return new self(sprintf(
			"Recursive query scope '%s' detected for collection '%s' (%s).",
			$scope,
			$collection,
			implode(' -> ', $chain),
		));
	}
}
