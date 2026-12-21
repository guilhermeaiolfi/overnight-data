<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use Closure;
use ON\Data\ORM\Exception\NonTransactionalFlushException;
use ON\Data\ORM\Exception\PersistenceException;
use ON\Data\ORM\Exception\PostCommitPublicationException;
use ON\Data\ORM\Persistence\Internal\FlushAttempt;
use ON\Data\ORM\Representation\Sync\RepresentationSyncer;
use ON\Data\ORM\Representation\Sync\StagedSync;
use ON\Data\ORM\SessionContext;
use Throwable;

final class FlushExecutor
{
	private CommandExecutorInterface $executor;
	private RepresentationSyncer $syncer;
	private FlushCompiler $compiler;
	private FieldGeneratorApplier $fieldGenerators;

	public function __construct(
		CommandExecutorInterface $executor,
		?RepresentationSyncer $syncer = null,
		?FlushCompiler $compiler = null,
		private ?FlushObserverInterface $observer = null,
		?FieldGeneratorApplier $fieldGenerators = null,
	) {
		$this->executor = $executor;
		$this->syncer = $syncer ?? new RepresentationSyncer();
		$this->compiler = $compiler ?? new FlushCompiler();
		$this->fieldGenerators = $fieldGenerators ?? new FieldGeneratorApplier();
	}

	public function getObserver(): ?FlushObserverInterface
	{
		return $this->observer;
	}

	public function withObserver(?FlushObserverInterface $observer): self
	{
		$flusher = clone $this;
		$flusher->observer = $observer;

		return $flusher;
	}

	/** @internal */
	public function assertCanFlush(SessionContext $context): void
	{
		$this->requireTransactionalExecutor($context);
	}

	/**
	 * @param (Closure(): void)|null $prepare Session preparation to run before planning.
	 * @param (Closure(FlushResult): void)|null $beforeCommit Callback executed inside the transaction after writes, before commit.
	 * @param (Closure(FlushResult): void)|null $afterCommit Callback executed immediately after commit and session publication, before observer post-commit hooks.
	 */
	public function flush(
		SessionContext $context,
		?string $label = null,
		?Closure $prepare = null,
		?FlushPlanTransformerInterface $transformer = null,
		?Closure $beforeCommit = null,
		?Closure $afterCommit = null,
	): FlushResult {
		$executor = $this->requireTransactionalExecutor($context);

		return $this->observe($label, function () use (
			$context,
			$executor,
			$prepare,
			$transformer,
			$beforeCommit,
			$afterCommit,
			$label,
		): FlushResult {
			$prepare?->__invoke();

			return $this->execute(
				$context,
				$executor,
				$this->syncer->plan($context),
				$transformer,
				null,
				$beforeCommit,
				$afterCommit,
				$label,
			);
		});
	}

	/**
	 * @internal Execute a flush from an already planned scalar sync.
	 * @param (Closure(FlushResult): void)|null $onBeforeCommit Callback executed inside the transaction when writes are planned.
	 * @param (Closure(FlushResult): void)|null $beforeCommit Callback executed inside the transaction after writes, before commit.
	 * @param (Closure(FlushResult): void)|null $afterCommit Callback executed immediately after commit and session publication, before observer post-commit hooks.
	 */
	public function flushStaged(
		SessionContext $context,
		StagedSync $stagedSync,
		?string $label = null,
		?FlushPlanTransformerInterface $transformer = null,
		?Closure $onBeforeCommit = null,
		?Closure $beforeCommit = null,
		?Closure $afterCommit = null,
	): FlushResult {
		$executor = $this->requireTransactionalExecutor($context);

		return $this->observe($label, fn (): FlushResult => $this->execute(
			$context,
			$executor,
			$stagedSync,
			$transformer,
			$onBeforeCommit,
			$beforeCommit,
			$afterCommit,
			$label,
		));
	}

	private function requireTransactionalExecutor(SessionContext $context): TransactionalCommandExecutorInterface
	{
		$executor = $this->executor;
		if (! $executor instanceof TransactionalCommandExecutorInterface) {
			throw new NonTransactionalFlushException(sprintf(
				"Flush requires a command executor that implements %s; '%s' does not. Non-transactional flush is not supported.",
				TransactionalCommandExecutorInterface::class,
				$this->executor::class,
			));
		}

		$context->assertNoPendingFlush('flush session');

		if ($executor->isInTransaction() === true) {
			throw new PersistenceException('Flush requires an outermost transaction; the executor already has an active transaction.');
		}

		return $executor;
	}

	/**
	 * @param Closure(): FlushResult $action
	 */
	private function observe(?string $label, Closure $action): FlushResult
	{
		$this->observer?->beginFlush($label);
		$failure = null;

		try {
			return $action();
		} catch (Throwable $exception) {
			$failure = $exception;

			throw $exception;
		} finally {
			if ($this->observer !== null) {
				try {
					$this->observer->endFlush();
				} catch (Throwable $endFlushException) {
					if ($failure === null) {
						throw $endFlushException;
					}
				}
			}
		}
	}

	/**
	 * @param (Closure(FlushResult): void)|null $onBeforeCommit
	 * @param (Closure(FlushResult): void)|null $beforeCommit
	 * @param (Closure(FlushResult): void)|null $afterCommit
	 */
	private function execute(
		SessionContext $context,
		TransactionalCommandExecutorInterface $executor,
		StagedSync $stagedSync,
		?FlushPlanTransformerInterface $transformer,
		?Closure $onBeforeCommit,
		?Closure $beforeCommit,
		?Closure $afterCommit,
		?string $label,
	): FlushResult {
		$context->beginPendingFlush();
		$publicationFailure = null;

		try {
			$reconciliation = $stagedSync->reconciliation();
			$reconciliation->observeAdmitted($context->getRepresentations());
			$changeSet = ChangeSet::capture($context, $stagedSync->getRecordFieldUpdates());
			$plan = $this->compiler->compile($changeSet, $transformer);
			$attempt = new FlushAttempt($plan, $this->observer, $this->fieldGenerators);

			if ($plan->isEmpty() && $beforeCommit === null) {
				$result = new FlushResult($stagedSync->getSyncPlans(), [], $changeSet);
			} else {
				$result = $executor->transaction(static function () use (
					$executor,
					$plan,
					$attempt,
					$context,
					$stagedSync,
					$changeSet,
					$beforeCommit,
					$onBeforeCommit,
					$reconciliation,
				): FlushResult {
					if (! $plan->isEmpty()) {
						$attempt->execute($executor);
						$attempt->validatePublication($context);
					}

					$result = new FlushResult($stagedSync->getSyncPlans(), $attempt->getExecutedWrites(), $changeSet);
					if (! $plan->isEmpty()) {
						$onBeforeCommit?->__invoke($result);
					}
					$beforeCommit?->__invoke($result);
					$reconciliation->prepare($context->getRepresentations(), $result->getExecutedWrites());

					return $result;
				});
			}

			try {
				$attempt->publish($context, $stagedSync);
				$reconciliation->publish();
			} catch (Throwable $failure) {
				if ($result->getExecutedWrites() === []) {
					throw $failure;
				}
				$publicationFailure = new PostCommitPublicationException($result, $failure);
			}
		} finally {
			$context->endPendingFlush();
		}

		// WriteBatch and history must see the commit even if a DTO could not be updated.
		try {
			$afterCommit?->__invoke($result);
		} catch (Throwable $failure) {
			if ($publicationFailure === null) {
				throw $failure;
			}
		}

		try {
			$this->observer?->afterCommit($result, $label);
		} finally {
			if ($publicationFailure !== null) {
				throw $publicationFailure;
			}
		}

		return $result;
	}
}
