<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

/**
 * @internal Shared runtime-only behavior registrations across derived {@see BehaviorResolver} views.
 */
final class RuntimeBehaviors
{
	/** @var array<string, array<class-string<Behavior>, array<string, mixed>>> */
	public array $collections = [];

	/** @var array<class-string<RegistryBehavior>, array<string, mixed>> */
	public array $registry = [];
}
