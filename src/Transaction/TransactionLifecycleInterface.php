<?php

declare(strict_types=1);

namespace ON\Data\Transaction;

interface TransactionLifecycleInterface
{
	public function currentTransaction(): ?TransactionScopeInterface;
}
