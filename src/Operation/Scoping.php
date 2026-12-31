<?php

declare(strict_types=1);

namespace ON\Data\Operation;

use ON\Data\Hook\HookScope;
use ON\Data\Hook\Metadata;
use ON\Data\Query\Scope\ScopeContext;

final class Scoping extends HookScope
{
	/** @internal */
	public function __construct(
		Metadata $metadata,
		private readonly ScopeContext $context,
		private readonly ?OperationContext $operation,
	) {
		parent::__construct($metadata);
	}

	public function getContext(): ScopeContext
	{
		$this->getStorage();

		return $this->context;
	}

	/** Only the root source inherits the operation permission, even on a self-join. */
	public function getOperation(): ?OperationContext
	{
		$this->getStorage();

		return $this->operation;
	}
}
