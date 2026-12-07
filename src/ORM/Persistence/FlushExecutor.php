<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use Closure;
use ON\Data\ORM\Exception\NonTransactionalFlushException;
use ON\Data\ORM\Exception\PersistenceException;
use ON\Data\ORM\History\FlushCapture;
use ON\Data\ORM\History\FlushHistory;
use ON\Data\ORM\History\HistoryException;
use ON\Data\ORM\Representation\Sync\RepresentationSyncer;
use ON\Data\ORM\SessionContext;
use Throwable;

final class FlushExecutor
{
	private CommandExecutorInterface $executor;
	private RepresentationSyncer $syncer;
	private FlushCompiler $compiler;
	private FieldGeneratorApplier $fieldGenerators;
	private AffectedRowsValidator $affectedRows;

	public function __construct(
		CommandExecutorInterface $executor,
		?RepresentationSyncer $syncer = null,
		?FlushCompiler $compiler = null,
		private ?FlushHistory $history = null,
		?FieldGeneratorApplier $fieldGenerators = null,
		?AffectedRowsValidator $affectedRows = null,
	) {
		$this->executor = $executor;
		$this->syncer = $syncer ?? new RepresentationSyncer();
		$this->compiler = $compiler ?? new FlushCompiler();
		$this->fieldGenerators = $fieldGenerators ?? new FieldGeneratorApplier();
		$this->affectedRows = $affectedRows ?? new AffectedRowsValidator();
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

	/** @param (Closure(): void)|null $prepare Session preparation to run before planning. */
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

		if ($executor instanceof CommandExecutor) {
			$executor->assertTransactional();
		}

		$this->history?->beginWrite();

		try {
			if ($executor->isInTransaction() === true) {
				throw $this->history !== null
					? HistoryException::activeTransaction()
					: new PersistenceException('Flush requires an outermost transaction; the executor already has an active transaction.');
			}

			return $this->executeFlush($executor, $context, $prepare, $label);
		} finally {
			$this->history?->endWrite();
		}
	}

	private function executeFlush(
		TransactionalCommandExecutorInterface $transactionalExecutor,
		SessionContext $context,
		?Closure $prepare,
		?string $label,
	): FlushResult {
		$prepare?->__invoke();
		$checkpoint = $context->checkpoint();
		$capture = $this->history !== null ? new FlushCapture() : null;

		try {
			$syncResult = $this->syncer->sync($context);
			$changeSet = ChangeSet::capture($context);
			$plan = $this->compiler->compile($changeSet);
			$attempt = new FlushAttempt($plan, $capture, $this->fieldGenerators, $this->affectedRows);

			if (! $plan->isEmpty()) {
				$transactionalExecutor->transaction(static function () use ($attempt, $transactionalExecutor, $context): void {
					$attempt->execute($transactionalExecutor);
					$attempt->validatePublication($context);
				});
			}
		} catch (Throwable $exception) {
			$checkpoint->restore();

			throw $exception;
		}

		$attempt->publish($context);

		if ($capture !== null) {
			$this->history?->recordCommitted($capture->getChanges(), $label);
		}

		return new FlushResult(
			$syncResult->getSyncPlans(),
			$attempt->getCommandResults(),
		);
	}
}
