<?php

declare(strict_types=1);

namespace ON\Data\Transaction;

use Closure;

interface TransactionLifecycleInterface
{
	/**
	 * Returns 0 when no managed transaction is active, 1 for the root transaction,
	 * or 2+ for nested savepoint scopes.
	 */
	public function transactionDepth(): int;

	/**
	 * Registers callbacks on the active managed transaction or savepoint scope.
	 * Callbacks registered inside a savepoint promote into the enclosing scope on release.
	 *
	 * @param Closure(): void $onCommit
	 * @param (Closure(): void)|null $onRollback
	 * @param (Closure(): void)|null $onIndeterminate
	 */
	public function onTransactionComplete(
		Closure $onCommit,
		?Closure $onRollback = null,
		?Closure $onIndeterminate = null,
	): void;
}
