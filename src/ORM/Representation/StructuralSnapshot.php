<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation;

/** @internal Immutable structural snapshot of an object's class and property values. */
final readonly class StructuralSnapshot
{
	/** @param array<array-key, mixed> $properties */
	public function __construct(
		public string $class,
		public array $properties,
	) {
	}
}
