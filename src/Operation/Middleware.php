<?php

declare(strict_types=1);

namespace ON\Data\Operation;

use Closure;
use ON\Data\Hook\HookScope;
use ON\Data\Hook\Metadata;

final class Middleware extends HookScope
{
	/** @internal */
	public function __construct(Metadata $metadata, private ?Closure $next)
	{
		parent::__construct($metadata);
	}

	public function next(): mixed
	{
		$this->getStorage();

		return ($this->next)();
	}

	protected function expire(): void
	{
		$this->next = null;
		parent::expire();
	}
}
