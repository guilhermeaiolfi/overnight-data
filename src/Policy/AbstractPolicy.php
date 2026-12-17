<?php

declare(strict_types=1);

namespace ON\Data\Policy;

use ON\Data\Operation\OperationContext;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;

/**
 * Deny-by-default base collection policy.
 */
abstract class AbstractPolicy implements CollectionPolicyInterface
{
	public function before(OperationContext $context): ?bool
	{
		return null;
	}

	public function list(OperationContext $context): bool
	{
		return false;
	}

	public function get(OperationContext $context): bool
	{
		return false;
	}

	public function create(OperationContext $context): bool
	{
		return false;
	}

	public function update(OperationContext $context): bool
	{
		return false;
	}

	public function delete(OperationContext $context): bool
	{
		return false;
	}

	/**
	 * @return list<string>
	 */
	public function covers(OperationContext $context): array
	{
		return [];
	}

	/**
	 * @return list<string>
	 */
	public function readableFields(OperationContext $context): array
	{
		return ['*'];
	}

	/**
	 * @return list<string>
	 */
	public function writableFields(OperationContext $context): array
	{
		return ['*'];
	}

	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		return null;
	}
}
