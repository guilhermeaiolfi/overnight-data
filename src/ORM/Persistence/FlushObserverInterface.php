<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

interface FlushObserverInterface
{
	public function beginFlush(?string $label = null): FlushScopeInterface;
}
