<?php

declare(strict_types=1);

namespace ON\Data\Policy;

use ON\Data\Definition\Relation\FixedTargetRelationInterface;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\Exception\AccessDeniedException;

/**
 * Evaluates the registered policy for a collection operation.
 */
final readonly class PolicyGate
{
	private PolicyResolver $policies;

	public function __construct(?PolicyResolver $policies = null)
	{
		$this->policies = $policies ?? new PolicyResolver();
	}

	public function authorize(OperationContext $context): void
	{
		if (! $this->can($context)) {
			throw AccessDeniedException::forUser($context->user);
		}
	}

	public function can(OperationContext $context): bool
	{
		$policy = $this->policies->forCollection($context->collection);
		if ($policy === null) {
			return false;
		}

		$permission = $context->permission;
		$allowed = $policy->before($context);
		if ($allowed === null && $permission instanceof Action) {
			$allowed = $this->isCoveredByParent($context) || $policy->{$permission->value}($context);
		}
		if (! $allowed) {
			return false;
		}

		if ($context->data !== []) {
			$writable = $policy->writableFields($context);
			if (! in_array('*', $writable, true)) {
				$aliases = $context->collection->getFieldAliases();
				foreach ($context->data as $name => $_) {
					if (array_diff($aliases[$name] ?? [$name], $writable) !== []) {
						return false;
					}
				}
			}
		}

		if ($context->fields !== []) {
			$readable = $this->policies->readableFields($context);
			foreach ($context->fields as $key => $value) {
				$name = is_int($key) ? $value : $key;
				if (! is_string($name) || ($name !== '*' && ! in_array($name, $readable, true))) {
					return false;
				}
			}
		}

		return true;
	}

	private function isCoveredByParent(OperationContext $context): bool
	{
		$parent = $context->parent;
		if ($parent === null || $context->relation === null || $parent->user !== $context->user) {
			return false;
		}

		$relation = $parent->collection->getRelation($context->relation);
		if (! $relation instanceof FixedTargetRelationInterface || $relation->getCollection() !== $context->collection) {
			return false;
		}

		$action = match ($parent->operation) {
			Action::Get, Action::List => $relation->getCardinality()->isMany() ? Action::List : Action::Get,
			Action::Create, Action::Update => Action::Create,
			default => null,
		};
		$relations = $this->policies->forCollection($parent->collection)?->covers($parent) ?? [];

		return $context->permission === $action
			&& in_array($context->relation, $relations, true)
			&& $this->can($parent);
	}
}
