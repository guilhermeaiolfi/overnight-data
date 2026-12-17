<?php

declare(strict_types=1);

namespace ON\Data\Policy;

use ON\Data\Operation\OperationContext;

/**
 * Policy permitting all actions and permissions on a collection.
 */
final class AllowAllPolicy extends AbstractPolicy
{
	public function before(OperationContext $context): ?bool
	{
		return true;
	}
}
