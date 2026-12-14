<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use Closure;
use ON\Data\ORM\Exception\NonTransactionalFlushException;
use ON\Data\ORM\Exception\PersistenceException;
use ON\Data\ORM\Persistence\Internal\FlushAttempt;
use ON\Data\ORM\Representation\Sync\RepresentationSyncer;
use ON\Data\ORM\SessionContext;
use ON\Data\Transaction\TransactionLifecycleInterface;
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

	/**
	 * @param (Closure(): void)|null $prepare Session preparation to run before planning.
	 * @param (Closure(FlushResult): void)|null $beforeCommit Callback executed inside the transaction after writes and publication validation, before commit.
	 */
	public function flush(
		SessionContext $context,
		?string $label = null,
		?Closure $prepare = null,
		?FlushPlanTransformerInterface $transformer = null,
		?Closure $beforeCommit = null,
		bool $allowSavepoint = false,
	): FlushResult {
		$executor = $this->executor;
		if (! $executor instanceof TransactionalCommandExecutorInterface) {
			throw new NonTransactionalFlushException(sprintf(
				"Flush requires a command executor that implements %s; '%s' does not. Non-transactional flush is not supported.",
				TransactionalCommandExecutorInterface::class,
				$this->executor::class,
			));
		}

		$context->assertNoPendingFlush('flush session');

		$nested = false;
		$outerDepth = 0;
		if ($executor->isInTransaction() === true) {
			if (! $allowSavepoint) {
				throw new PersistenceException('Flush requires an outermost transaction; the executor already has an active transaction.');
			}

			if (! $executor instanceof TransactionLifecycleInterface || ($outerDepth = $executor->transactionDepth()) === 0) {
				throw new PersistenceException('Nested savepoint flush requires a transaction-lifecycle-aware executor inside a managed outer transaction.');
			}

			$nested = true;
		}

		$observer = $this->observer;
		$observer?->beginFlush($label);
		$observerActive = $observer !== null;
		$pendingGuardAcquired = false;
		$deferred = false;

		$releasePending = static function () use ($context, &$pendingGuardAcquired): void {
			if ($pendingGuardAcquired) {
				$context->endPendingFlush();
				$pendingGuardAcquired = false;
			}
		};

		$releaseObserver = static function () use ($observer, &$observerActive): void {
			if ($observerActive) {
				$observerActive = false;
				$observer?->endFlush();
			}
		};

		try {
			$prepare?->__invoke();

			// Lock session state before compilation/transforms so transformers and beforeCommit cannot alter live state.
			$context->beginPendingFlush();
			$pendingGuardAcquired = true;

			$stagedSync = $this->syncer->plan($context);
			$changeSet = ChangeSet::capture($context, $stagedSync->getRecordFieldUpdates());
			$plan = $this->compiler->compile($changeSet, $transformer);
			$attempt = new FlushAttempt($plan, $observer, $this->fieldGenerators);

			$complete = static function (FlushResult $result, FlushOutcome $outcome, bool $publish) use (
				$attempt,
				$context,
				$stagedSync,
				$observer,
				$label,
				$releasePending,
				$releaseObserver,
				&$deferred,
			): void {
				if (! $result->settle($outcome)) {
					return;
				}

				try {
					if ($publish) {
						try {
							$attempt->publish($context, $stagedSync);
						} finally {
							$releasePending();
						}
						$observer?->afterCommit($result, $label);
					} else {
						$releasePending();
					}
				} finally {
					if ($deferred) {
						$releaseObserver();
					}
				}
			};

			if ($plan->isEmpty() && $beforeCommit === null) {
				$result = new FlushResult($stagedSync->getSyncPlans(), [], FlushOutcome::Pending);

				if ($nested) {
					assert($executor instanceof TransactionLifecycleInterface);
					$deferred = true;
					$executor->onTransactionComplete(
						static fn () => $complete($result, FlushOutcome::Committed, true),
						static fn () => $complete($result, FlushOutcome::RolledBack, false),
						static fn () => $complete($result, FlushOutcome::Indeterminate, false),
					);

					return $result;
				}

				$complete($result, FlushOutcome::Committed, true);

				return $result;
			}

			/** @var ?FlushResult $flushResult */
			$flushResult = null;

			try {
				$result = $executor->transaction(static function () use (
					$executor,
					$nested,
					$outerDepth,
					$plan,
					$attempt,
					$context,
					$stagedSync,
					$beforeCommit,
					$complete,
					&$flushResult,
					&$deferred,
				): FlushResult {
					if ($nested) {
						assert($executor instanceof TransactionLifecycleInterface);
						if ($executor->transactionDepth() <= $outerDepth) {
							throw new PersistenceException('Nested savepoint flush requires an isolated savepoint transaction scope.');
						}
					}

					if (! $plan->isEmpty()) {
						$attempt->execute($executor);
						$attempt->validatePublication($context);
					}

					$flushResult = new FlushResult(
						$stagedSync->getSyncPlans(),
						$attempt->getExecutedWrites(),
						FlushOutcome::Pending,
					);

					if ($executor instanceof TransactionLifecycleInterface && $executor->transactionDepth() > 0) {
						$executor->onTransactionComplete(
							static fn () => $complete($flushResult, FlushOutcome::Committed, true),
							static fn () => $complete($flushResult, FlushOutcome::RolledBack, false),
							static fn () => $complete($flushResult, FlushOutcome::Indeterminate, false),
						);
						if ($nested) {
							$deferred = true;
						}
					}

					$beforeCommit?->__invoke($flushResult);

					return $flushResult;
				});
			} catch (Throwable $error) {
				$deferred = false;
				$flushResult?->settle(FlushOutcome::RolledBack);

				throw $error;
			}

			if (! $nested) {
				$complete($result, FlushOutcome::Committed, true);
			}

			return $result;
		} finally {
			if (! $deferred) {
				$releasePending();
				$releaseObserver();
			}
		}
	}
}
