<?php

declare(strict_types=1);

namespace ON\Data\Transaction;

use Closure;

interface TransactionScopeInterface
{
	/**
	 * @param Closure(): void $callback
	 */
	public function afterCommit(Closure $callback): void;

	/**
	 * @param Closure(): void $callback
	 */
	public function afterRollback(Closure $callback): void;

	/**
	 * @param Closure(): void $callback
	 */
	public function afterIndeterminate(Closure $callback): void;
}
