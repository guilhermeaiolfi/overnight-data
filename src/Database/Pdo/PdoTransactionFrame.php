<?php

declare(strict_types=1);

namespace ON\Data\Database\Pdo;

use Closure;
use ON\Data\Transaction\TransactionScopeInterface;
use RuntimeException;
use Throwable;

/**
 * Tracks lifecycle callbacks and rollback-only state for one managed PDO transaction or savepoint.
 *
 * @internal
 */
final class PdoTransactionFrame implements TransactionScopeInterface
{
	private bool $active = true;

	private bool $rollbackOnly = false;

	private ?Throwable $rollbackCause = null;

	/** @var list<Closure(): void> */
	private array $afterCommit = [];

	/** @var list<Closure(): void> */
	private array $afterRollback = [];

	/** @var list<Closure(): void> */
	private array $afterIndeterminate = [];

	public function afterCommit(Closure $callback): void
	{
		$this->assertActive();
		$this->afterCommit[] = $callback;
	}

	public function afterRollback(Closure $callback): void
	{
		$this->assertActive();
		$this->afterRollback[] = $callback;
	}

	public function afterIndeterminate(Closure $callback): void
	{
		$this->assertActive();
		$this->afterIndeterminate[] = $callback;
	}

	public function markRollbackOnly(Throwable $cause): void
	{
		if (! $this->rollbackOnly) {
			$this->rollbackOnly = true;
			$this->rollbackCause = $cause;
		}
	}

	public function isRollbackOnly(): bool
	{
		return $this->rollbackOnly;
	}

	public function getRollbackCause(): ?Throwable
	{
		return $this->rollbackCause;
	}

	public function promoteInto(self $parent): void
	{
		if (! $this->active) {
			return;
		}

		$this->active = false;
		$afterCommit = $this->afterCommit;
		$afterRollback = $this->afterRollback;
		$afterIndeterminate = $this->afterIndeterminate;
		$this->afterCommit = [];
		$this->afterRollback = [];
		$this->afterIndeterminate = [];

		if (! $parent->active) {
			return;
		}

		foreach ($afterCommit as $callback) {
			$parent->afterCommit[] = $callback;
		}
		foreach ($afterRollback as $callback) {
			$parent->afterRollback[] = $callback;
		}
		foreach ($afterIndeterminate as $callback) {
			$parent->afterIndeterminate[] = $callback;
		}
	}

	public function drainCommit(): void
	{
		if (! $this->active) {
			return;
		}

		$this->active = false;
		$callbacks = $this->afterCommit;
		$this->afterCommit = [];
		$this->afterRollback = [];
		$this->afterIndeterminate = [];

		$this->invokeAll($callbacks);
	}

	public function drainRollback(): void
	{
		if (! $this->active) {
			return;
		}

		$this->active = false;
		$callbacks = array_reverse($this->afterRollback);
		$this->afterCommit = [];
		$this->afterRollback = [];
		$this->afterIndeterminate = [];

		$this->invokeAll($callbacks);
	}

	public function drainIndeterminate(): void
	{
		if (! $this->active) {
			return;
		}

		$this->active = false;
		$callbacks = array_reverse($this->afterIndeterminate);
		$this->afterCommit = [];
		$this->afterRollback = [];
		$this->afterIndeterminate = [];

		$this->invokeAll($callbacks);
	}

	private function assertActive(): void
	{
		if (! $this->active) {
			throw new RuntimeException('Cannot register transaction callbacks on an inactive transaction scope.');
		}
	}

	/**
	 * @param list<Closure(): void> $callbacks
	 */
	private function invokeAll(array $callbacks): void
	{
		$firstError = null;

		foreach ($callbacks as $callback) {
			try {
				$callback();
			} catch (Throwable $error) {
				$firstError ??= $error;
			}
		}

		if ($firstError !== null) {
			throw $firstError;
		}
	}
}
