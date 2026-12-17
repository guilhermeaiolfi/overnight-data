<?php

declare(strict_types=1);

namespace ON\Data\Definition;

use ON\Data\Definition\Exception\UnbuiltDefinitionException;
use ON\Data\Support\DefinitionNode;

/**
 * Shared runtime readiness check rejecting unbuilt authoring definitions at runtime boundaries.
 */
final class RuntimeDefinition
{
	public static function assertBuilt(DefinitionInterface $definition, ?string $context = null): void
	{
		if (! $definition instanceof MutableDefinitionInterface && (! $definition instanceof DefinitionNode || $definition->isBuilt())) {
			return;
		}

		throw new UnbuiltDefinitionException(sprintf(
			"Cannot use authoring definition '%s' (%s)%s. Call Definitions::build() and pass the built Registry collection instead.",
			$definition->getName(),
			$definition::class,
			$context !== null && $context !== '' ? ' in ' . $context : '',
		));
	}
}
