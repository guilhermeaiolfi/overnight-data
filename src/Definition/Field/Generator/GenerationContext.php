<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field\Generator;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;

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
	}
}
