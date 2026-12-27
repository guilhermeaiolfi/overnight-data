<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Resolver;

use ON\Data\Definition\Relation\RelationTarget;
use ON\Data\Mapper\MappingNode;
use ON\Data\Mapper\MappingRuntime;
use ON\Data\Mapper\Resolution\BranchNodeResolution;
use ON\Data\Mapper\Resolution\BranchNodeResolutionInterface;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;
use ON\Data\Mapper\Resolution\ResolutionNodeInterface;
use ON\Data\Mapper\Support\BranchTargetInferrer;
use ON\Data\Mapper\Support\MappingArguments;

final class DefinitionNodeResolver implements CacheableNodeResolverInterface
{
	public function resolve(
		MappingNode $node,
		MappingRuntime $runtime,
	): LeafNodeResolutionInterface|BranchNodeResolutionInterface|null {
		$definition = MappingArguments::definition($node->getArguments());
		if ($definition === null || ! is_string($node->getName())) {
			return null;
		}

		$field = $definition->getField($node->getName());
		if ($field !== null) {
			return LeafNodeResolution::fromField($field);
		}

		$relation = $definition->getRelation($node->getName());
		if ($relation === null) {
			return null;
		}

		if (! BranchTargetInferrer::isStructuralValue($node->getValue())) {
			return null;
		}

		$inferrer = $runtime->getSharedInstance(BranchTargetInferrer::class);

		$reflectionTarget = $inferrer->inferFromReflection($node);
		$genericTarget = $inferrer->inferGenericTarget($node->getParentTarget());
		$collection = $relation->getCardinality()->isMany();
		$target = ($collection ? null : $inferrer->existingTarget($node)) ?? $reflectionTarget['target'] ?? $genericTarget;
		if ($target === null) {
			return null;
		}

		return BranchNodeResolution::named(
			name: $relation->getName(),
			target: $target,
			arguments: $inferrer->replaceDefinitionArguments(
				$node->getArguments(),
				$definition,
				RelationTarget::requireFixed($relation)->getCollection(),
			),
			collection: $collection,
		);
	}

	public function isResolutionCacheable(
		MappingNode $node,
		?ResolutionNodeInterface $resolution,
		MappingRuntime $runtime,
	): bool {
		if ($resolution instanceof LeafNodeResolutionInterface) {
			return true;
		}

		if ($resolution instanceof BranchNodeResolutionInterface) {
			return false;
		}

		$definition = MappingArguments::definition($node->getArguments());
		if ($definition === null || ! is_string($node->getName())) {
			return true;
		}

		if ($definition->getField($node->getName()) !== null) {
			return true;
		}

		return $definition->getRelation($node->getName()) === null;
	}
}
