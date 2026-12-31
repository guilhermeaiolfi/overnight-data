<?php

declare(strict_types=1);

namespace ON\Data\Policy;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Operation\OperationContext;
use ON\Data\Support\SimpleContainer;
use Psr\Container\ContainerInterface;
use ReflectionClass;

/**
 * Resolves compiled collection policies and computes policy-filtered readable members.
 */
final readonly class PolicyResolver
{
	private ContainerInterface $container;

	public function __construct(?ContainerInterface $container = null)
	{
		$this->container = $container ?? new SimpleContainer();
	}

	public function forCollection(CollectionInterface $collection): ?CollectionPolicyInterface
	{
		$collection->assertBuilt(self::class);

		$class = $collection->getMetadata(DefinitionMetadata::POLICY);
		if ($class === null) {
			return null;
		}

		if (! is_string($class) || ! is_a($class, CollectionPolicyInterface::class, true)) {
			throw new InvalidArgumentException(sprintf(
				"Invalid policy '%s' for collection '%s'.",
				is_string($class) ? $class : get_debug_type($class),
				$collection->getName(),
			));
		}

		if ((new ReflectionClass($class))->isAbstract()) {
			throw new InvalidArgumentException(sprintf(
				"Policy '%s' for collection '%s' must be a concrete class.",
				$class,
				$collection->getName(),
			));
		}

		$policy = $this->container->get($class);
		if (! $policy instanceof CollectionPolicyInterface) {
			throw new InvalidArgumentException(sprintf(
				"Resolved policy for collection '%s' must implement %s, %s given.",
				$collection->getName(),
				CollectionPolicyInterface::class,
				get_debug_type($policy),
			));
		}

		return $policy;
	}

	/**
	 * @return list<string>
	 */
	public function readableFields(OperationContext $context): array
	{
		$allowed = $this->forCollection($context->collection)?->readableFields($context) ?? [];
		$visible = $context->collection->getVisibleFields();
		foreach ($context->collection->getRelations() as $relation) {
			$visible[] = $relation->getName();
		}

		return in_array('*', $allowed, true) ? $visible : array_values(array_intersect($visible, $allowed));
	}
}
