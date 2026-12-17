<?php

declare(strict_types=1);

namespace ON\Data\Support;

/**
 * Minimal, container-agnostic service resolver for policies, behaviors, and build-time services.
 */
interface ServiceResolverInterface
{
	/**
	 * @template T of object
	 * @param class-string<T> $id
	 * @return T
	 */
	public function resolve(string $id): object;
}
