<?php

declare(strict_types=1);

namespace ON\Data\Definition;

/**
 * Centralized plain-data metadata paths compiled by {@see Definitions::build()}
 * and read by Policy and Behavior runtimes.
 */
final class DefinitionMetadata
{
	public const string POLICY = 'data.policy';

	public const string BEHAVIORS = 'data.behaviors';

	public const string REGISTRY_BEHAVIORS = 'data.registryBehaviors';
}
