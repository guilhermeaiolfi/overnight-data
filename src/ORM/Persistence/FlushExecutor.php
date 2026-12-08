<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use Closure;
use ON\Data\ORM\Exception\NonTransactionalFlushException;
use ON\Data\ORM\Exception\PersistenceException;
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

		if ($executor->isInTransaction() === true) {
			throw new PersistenceException('Flush requires an outermost transaction; the executor already has an active transaction.');
		}

		$scope = $this->observer?->beginFlush($label);

		try {
			$result = $this->executeFlush($executor, $context, $prepare, $scope);
			$scope?->afterCommit();

			return $result;
		} finally {
			$scope?->end();
		}
	}

	private function executeFlush(
		TransactionalCommandExecutorInterface $transactionalExecutor,
		SessionContext $context,
		?Closure $prepare,
		?FlushScopeInterface $scope,
	): FlushResult {
		$prepare?->__invoke();
		$checkpoint = $context->checkpoint();

		try {
			$syncResult = $this->syncer->sync($context);
			$changeSet = ChangeSet::capture($context);
			$plan = $this->compiler->compile($changeSet);
			$attempt = new FlushAttempt($plan, $scope, $this->fieldGenerators, $this->affectedRows);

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

		return new FlushResult(
			$syncResult->getSyncPlans(),
			$attempt->getCommandResults(),
		);
	}
}
