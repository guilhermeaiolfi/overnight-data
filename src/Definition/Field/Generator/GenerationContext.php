<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field\Generator;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\RuntimeDefinition;

final readonly class GenerationContext
{
	/**
	 * @param array<string, mixed> $values
	 * @param array<string, mixed> $originalValues
	 */
	public function __construct(
		public CollectionInterface $collection,
		public FieldInterface $field,
		public array $values,
		public int $when,
		public mixed $arg = null,
		public array $originalValues = [],
	) {
		RuntimeDefinition::assertBuilt($collection, 'GenerationContext');
		if ($field->getParent() !== $collection) {
			if (! $field->getParent()->isBuilt()) {
				RuntimeDefinition::assertBuilt($field->getParent(), 'GenerationContext');
			}

			throw new InvalidArgumentException(sprintf(
				"Field '%s' does not belong to collection '%s'.",
				$field->getName(),
				$collection->getName(),
			));
		}
	}
}
