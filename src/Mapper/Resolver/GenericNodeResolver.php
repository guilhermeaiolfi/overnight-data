<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Resolver;

use ON\Data\Mapper\Mapper\ObjectMapperOptions;
use ON\Data\Mapper\MappingNode;
use ON\Data\Mapper\MappingRuntime;
use ON\Data\Mapper\Resolution\BranchNodeResolution;
use ON\Data\Mapper\Resolution\BranchNodeResolutionInterface;
use ON\Data\Mapper\Support\ArrayPathExpander;
use ON\Data\Mapper\Support\BranchTargetInferrer;
use stdClass;

final class GenericNodeResolver implements NodeResolverInterface
{
	public function resolve(
		MappingNode $node,
		MappingRuntime $runtime,
	): ?BranchNodeResolutionInterface {
		if ($node->isShallow()) {
			return null;
		}

		$value = $node->getValue();
		$parentTarget = $node->getParentTarget();
		$convertNestedObjects = ObjectMapperOptions::fromArguments($node->getArguments())
			->convertsNestedObjects();

		if (
			BranchTargetInferrer::isStdClassTarget($parentTarget)
			&& ! $convertNestedObjects
			&& is_object($value)
			&& $value::class !== stdClass::class
		) {
			return null;
		}

		if (! BranchTargetInferrer::isStructuralValue($value)) {
			return null;
		}

		$inferrer = $runtime->getSharedInstance(BranchTargetInferrer::class);

		$target = $inferrer->existingTarget($node) ?? $inferrer->inferGenericTarget($parentTarget);
		if ($target === null) {
			return null;
		}

		// Before mapping, a list index can still be part of a key such as "0.name".
		if ($node->traverse && $target === stdClass::class && is_array($value)) {
			[$value] = ArrayPathExpander::partition($value);
		}

		// Keep PHP list arrays as arrays under stdClass. Scalar lists pass through as
		// leaves; lists of structural items map as a collection of stdClass objects.
		// With convertNestedObjects off, lists of concrete user objects also pass through.
		if ($target === stdClass::class && is_array($value) && array_is_list($value)) {
			if ($value === []) {
				return null;
			}

			if (! $convertNestedObjects) {
				if (! BranchTargetInferrer::isStdClassBagList($value)) {
					return null;
				}

				return BranchNodeResolution::named(
					name: (string) $node->getName(),
					target: $target,
					arguments: $node->getArguments(),
					collection: true,
				);
			}

			if (! $this->isStructuralList($value)) {
				return null;
			}

			return BranchNodeResolution::named(
				name: (string) $node->getName(),
				target: $target,
				arguments: $node->getArguments(),
				collection: true,
			);
		}

		return BranchNodeResolution::named(
			name: (string) $node->getName(),
			target: $target,
			arguments: $node->getArguments(),
		);
	}

	/**
	 * @param list<mixed> $value
	 */
	private function isStructuralList(array $value): bool
	{
		foreach ($value as $item) {
			if (! BranchTargetInferrer::isStructuralValue($item)) {
				return false;
			}
		}

		return true;
	}
}
