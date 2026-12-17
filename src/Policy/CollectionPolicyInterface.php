<?php

declare(strict_types=1);

namespace ON\Data\Policy;

use ON\Data\Operation\OperationContext;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;

/**
 * Authorization contract for collection operations, field visibility, and row scoping.
 */
interface CollectionPolicyInterface
{
	/**
	 * Return null to use the standard action rules. Unrecognized permissions default to denial.
	 */
	public function before(OperationContext $context): ?bool;

	public function list(OperationContext $context): bool;

	public function get(OperationContext $context): bool;

	public function create(OperationContext $context): bool;

	public function update(OperationContext $context): bool;

	public function delete(OperationContext $context): bool;

	/**
	 * List the relations whose nested action checks this authorized operation can satisfy.
	 *
	 * @return list<string>
	 */
	public function covers(OperationContext $context): array;

	/**
	 * @return list<string>
	 */
	public function readableFields(OperationContext $context): array;

	/**
	 * @return list<string>
	 */
	public function writableFields(OperationContext $context): array;

	public function scope(mixed $user, ScopeContext $scope): ?Scope;
}
