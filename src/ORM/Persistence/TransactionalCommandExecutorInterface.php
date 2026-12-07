<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

interface TransactionalCommandExecutorInterface extends CommandExecutorInterface
{
	/**
	 * Returns null when the underlying adapter cannot report its transaction state.
	 * Adapters returning null must ensure transaction() runs at an outermost root
	 * commit boundary rather than nesting a savepoint inside an active transaction,
	 * because FlushExecutor and FlushReverter publish state immediately on return.
	 */
	public function isInTransaction(): ?bool;

	/**
	 * Runs the callback inside one database transaction.
	 * Commits when the callback returns normally.
	 * Rolls back and rethrows when the callback throws.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public function transaction(callable $callback): mixed;
}
