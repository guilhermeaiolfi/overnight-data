<?php

declare(strict_types=1);

namespace ON\Data\Definition;

/**
 * Shared runtime readiness check rejecting unbuilt authoring definitions at runtime boundaries.
 */
final class RuntimeDefinition
{
	public static function assertBuilt(DefinitionInterface $definition, ?string $context = null): void
	{
		$definition->assertBuilt($context);
	}
}
