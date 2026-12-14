<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use Closure;
use ON\Data\ORM\Exception\NonTransactionalFlushException;
use ON\Data\ORM\Exception\PersistenceException;
use ON\Data\ORM\Representation\Sync\RepresentationSyncer;
use ON\Data\ORM\Representation\Sync\StagedSync;
use ON\Data\ORM\SessionContext;
use ON\Data\Transaction\TransactionLifecycleInterface;
use ON\Data\Transaction\TransactionScopeInterface;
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
		private ?FlushObserverInterface $observer = null,
		?FieldGeneratorApplier $fieldGenerators = null,
		?AffectedRowsValidator $affectedRows = null,
	) {
		$this->executor = $executor;
		$this->syncer = $syncer ?? new RepresentationSyncer();
		$this->compiler = $compiler ?? new FlushCompiler();
		$this->fieldGenerators = $fieldGenerators ?? new FieldGeneratorApplier();
		$this->affectedRows = $affectedRows ?? new AffectedRowsValidator();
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
		FlushNestingMode $nesting = FlushNestingMode::Outermost,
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
		$outerScope = null;
		if ($executor->isInTransaction() === true) {
			if ($nesting !== FlushNestingMode::AllowSavepoint) {
				throw new PersistenceException('Flush requires an outermost transaction; the executor already has an active transaction.');
			}

			$outerScope = $executor instanceof TransactionLifecycleInterface
				? $executor->currentTransaction()
				: null;
			if (! $outerScope instanceof TransactionScopeInterface) {
				throw new PersistenceException('Nested savepoint flush requires a transaction-lifecycle-aware executor inside a managed outer transaction.');
			}

			$nested = true;
		}

		$scope = $this->observer?->beginFlush($label);
		$pendingGuardAcquired = false;
		$deferredToOuterTransaction = false;

		try {
			$prepare?->__invoke();

			$stagedSync = $this->syncer->plan($context);
			$changeSet = ChangeSet::capture($context, $stagedSync->getRecordFieldUpdates());
			$plan = $this->compiler->compile($changeSet, $transformer);
			$attempt = new FlushAttempt($plan, $scope, $this->fieldGenerators, $this->affectedRows);
			$outcomeHandle = new FlushOutcomeHandle(FlushOutcome::Pending);

			$context->beginPendingFlush();
			$pendingGuardAcquired = true;

			if (! $nested && $plan->isEmpty() && $beforeCommit === null) {
				$outcomeHandle->settle(FlushOutcome::Committed);
				$this->publishAndUnlock($attempt, $context, $stagedSync, $pendingGuardAcquired);
				$scope?->afterCommit();

				return new FlushResult($stagedSync->getSyncPlans(), [], [], $outcomeHandle);
			}

			$finishDeferred = static function (FlushOutcome $outcome, bool $publish) use (
				$outcomeHandle,
				$attempt,
				$context,
				$stagedSync,
				$scope,
			): void {
				$settled = false;
				if ($outcomeHandle->get() === FlushOutcome::Pending) {
					$outcomeHandle->settle($outcome);
					$settled = true;
				}
				if (! $settled) {
					return;
				}

				try {
					if ($publish) {
						try {
							$attempt->publish($context, $stagedSync);
						} finally {
							$context->endPendingFlush();
						}
						$scope?->afterCommit();
					} else {
						$context->endPendingFlush();
					}
				} finally {
					$scope?->end();
				}
			};

			if ($nested && $plan->isEmpty() && $beforeCommit === null) {
				assert($outerScope instanceof TransactionScopeInterface);
				$result = new FlushResult($stagedSync->getSyncPlans(), [], [], $outcomeHandle);
				$outerScope->afterCommit(static fn () => $finishDeferred(FlushOutcome::Committed, true));
				$outerScope->afterRollback(static fn () => $finishDeferred(FlushOutcome::RolledBack, false));
				$outerScope->afterIndeterminate(static fn () => $finishDeferred(FlushOutcome::Indeterminate, false));
				$deferredToOuterTransaction = true;

				return $result;
			}

			if ($nested) {
				$result = $executor->transaction(static function () use (
					$executor,
					$outerScope,
					$plan,
					$attempt,
					$context,
					$stagedSync,
					$outcomeHandle,
					$beforeCommit,
					$finishDeferred,
					&$deferredToOuterTransaction,
				): FlushResult {
					$savepointScope = $executor instanceof TransactionLifecycleInterface
						? $executor->currentTransaction()
						: null;
					if (! $savepointScope instanceof TransactionScopeInterface) {
						throw new PersistenceException('Nested savepoint flush requires an active transaction scope.');
					}
					if ($savepointScope === $outerScope) {
						throw new PersistenceException('Nested savepoint flush requires an isolated savepoint transaction scope.');
					}

					$savepointScope->afterCommit(static fn () => $finishDeferred(FlushOutcome::Committed, true));
					$savepointScope->afterRollback(static fn () => $finishDeferred(FlushOutcome::RolledBack, false));
					$savepointScope->afterIndeterminate(static fn () => $finishDeferred(FlushOutcome::Indeterminate, false));
					$deferredToOuterTransaction = true;

					if (! $plan->isEmpty()) {
						$attempt->execute($executor);
						$attempt->validatePublication($context);
					}

					$result = new FlushResult(
						$stagedSync->getSyncPlans(),
						$attempt->getCommandResults(),
						$attempt->getExecutedWrites(),
						$outcomeHandle,
					);

					$beforeCommit?->__invoke($result);

					return $result;
				});

				return $result;
			}

			$settledNonPending = false;

			try {
				$result = $executor->transaction(static function () use (
					$executor,
					$plan,
					$attempt,
					$context,
					$stagedSync,
					$outcomeHandle,
					$beforeCommit,
					&$settledNonPending,
				): FlushResult {
					if ($executor instanceof TransactionLifecycleInterface) {
						$txScope = $executor->currentTransaction();
						if ($txScope instanceof TransactionScopeInterface) {
							$txScope->afterCommit(static function () use ($outcomeHandle, &$settledNonPending): void {
								$outcomeHandle->settle(FlushOutcome::Committed);
								$settledNonPending = true;
							});
							$txScope->afterRollback(static function () use ($outcomeHandle, &$settledNonPending): void {
								$outcomeHandle->settle(FlushOutcome::RolledBack);
								$settledNonPending = true;
							});
							$txScope->afterIndeterminate(static function () use ($outcomeHandle, &$settledNonPending): void {
								$outcomeHandle->settle(FlushOutcome::Indeterminate);
								$settledNonPending = true;
							});
						}
					}

					if (! $plan->isEmpty()) {
						$attempt->execute($executor);
						$attempt->validatePublication($context);
					}

					$result = new FlushResult(
						$stagedSync->getSyncPlans(),
						$attempt->getCommandResults(),
						$attempt->getExecutedWrites(),
						$outcomeHandle,
					);

					$beforeCommit?->__invoke($result);

					return $result;
				});
			} catch (Throwable $error) {
				if (! $settledNonPending) {
					$outcomeHandle->settle(FlushOutcome::RolledBack);
				}

				throw $error;
			}

			$outcomeHandle->settle(FlushOutcome::Committed);
			$this->publishAndUnlock($attempt, $context, $stagedSync, $pendingGuardAcquired);
			$scope?->afterCommit();

			return $result;
		} finally {
			if (! $deferredToOuterTransaction) {
				if ($pendingGuardAcquired) {
					$context->endPendingFlush();
				}
				$scope?->end();
			}
		}
	}

	private function publishAndUnlock(
		FlushAttempt $attempt,
		SessionContext $context,
		StagedSync $stagedSync,
		bool &$pendingGuardAcquired,
	): void {
		try {
			$attempt->publish($context, $stagedSync);
		} finally {
			$context->endPendingFlush();
			$pendingGuardAcquired = false;
		}
	}
}
