<?php

declare(strict_types=1);

namespace ON\Data\ORM\Reconciliation;

use DomainException;

final class ReadonlyConflict extends DomainException
{
	public function __construct(public readonly string $path)
	{
		parent::__construct("Cannot reconcile readonly property '{$path}' before commit.");
	}
}
