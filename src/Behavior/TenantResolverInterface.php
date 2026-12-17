<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

interface TenantResolverInterface
{
	public function resolve(mixed $user): int|string|null;
}
