<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use Closure;
use ON\Data\ORM\Exception\NonTransactionalFlushException;
use ON\Data\ORM\History\FlushCapture;
use ON\Data\ORM\History\FlushHistory;
use ON\Data\ORM\History\HistoryException;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlanner;
use ON\Data\ORM\Representation\Sync\RepresentationSyncer;
use ON\Data\ORM\SessionContext;
use Throwable;

final class FlushExecutor
{
	private CommandExecutorInterface $executor;
	private RepresentationSyncer $syncer;
	private FlushScheduler $scheduler;
	private RelationPersistencePlanner $relationPlanner;

	public function __construct(
		CommandExecutorInterface $executor,
		?RepresentationSyncer $syncer = null,
		?FlushScheduler $scheduler = null,
		?RelationPersistencePlanner $relationPlanner = null,
		private ?FlushHistory $history = null,
	) {
		$this->executor = $executor;
		$this->syncer = $syncer ?? new RepresentationSyncer();
		$this->scheduler = $scheduler ?? new FlushScheduler($executor);
		$this->relationPlanner = $relationPlanner ?? new RelationPersistencePlanner();
	}

	public function getHistory(): ?FlushHistory
	{
		return $this->history;
	}

	public function withHistory(FlushHistory $history): self
	{
		$flusher = clone $this;
		$flusher->history = $history;

		return $flusher;
	}

	/** @param (Closure(): void)|null $prepare Session preparation to run before persistence under the history guard. */
	public function flush(SessionContext $context, ?string $label = null, ?Closure $prepare = null): FlushResult
	{
		$executor = $this->executor;
		if (! $executor instanceof TransactionalCommandExecutorInterface) {
			throw new NonTransactionalFlushException(sprintf(
				"Flush requires a command executor that implements %s; '%s' does not. Non-transactional flush is not supported.",
				TransactionalCommandExecutorInterface::class,
				$this->executor::class,
			));
		}

		if ($this->history === null) {
			return $this->flushInTransaction($executor, $context, $prepare);
		}

		$this->history->beginWrite();

		try {
			if ($executor->isInTransaction() === true) {
				throw HistoryException::activeTransaction();
			}

			return $this->flushInTransaction($executor, $context, $prepare, new FlushCapture(), $label);
		} finally {
			$this->history->endWrite();
		}
	}

	private function flushInTransaction(
		TransactionalCommandExecutorInterface $transactionalExecutor,
		SessionContext $context,
		?Closure $prepare,
		?FlushCapture $capture = null,
		?string $label = null,
	): FlushResult {
		$flush = null;
		$relationResult = null;
		$checkpoint = null;

		try {
			$result = $transactionalExecutor->transaction(function () use (
				$context,
				$capture,
				$prepare,
				&$checkpoint,
				&$flush,
				&$relationResult,
			): FlushResult {
				$prepare?->__invoke();
				$checkpoint = $context->checkpoint();
				$records = $context->getRecords();

				// Sync already-tracked representations into RecordState / relation state.
				$syncResult = $this->syncer->sync($context);
				$relationResult = $this->relationPlanner->plan($context);
				$flush = $this->scheduler->run(
					$records,
					$relationResult,
					true,
					$capture,
				);

				return new FlushResult(
					$syncResult->getSyncPlans(),
					$flush->getCommandResults(),
				);
			});
		} catch (Throwable $exception) {
			$checkpoint?->restore();

			throw $exception;
		}

		if ($flush instanceof DeferredFlushResult) {
			$flush->finalize();
		}

		if ($relationResult !== null) {
			foreach ($relationResult->getChanges() as $change) {
				$change->clearChanges();
			}
		}
		if ($capture !== null) {
			$this->history?->recordCommitted($capture->getChanges(), $label);
		}

		return $result;
	}
}
