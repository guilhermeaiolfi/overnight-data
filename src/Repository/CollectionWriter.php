<?php

declare(strict_types=1);

namespace ON\Data\Repository;

use Closure;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Session;
use ON\Data\Policy\PolicyGate;
use Throwable;

/**
 * Shared write lifecycle runner: PolicyGate -> authorized context snapshot ->
 * BehaviorResolver::run() -> Session::flush() with FlushHooks, optional pre-SQL
 * draft validation, optional beforeCommit receipt validation, and post-commit/rollback hooks.
 */
final readonly class CollectionWriter
{
	public function __construct(
		private PolicyGate $authorization,
		private BehaviorResolver $behaviors,
		private ?WriteValidatorInterface $validator = null,
	) {
	}

	/**
	 * Authorize an operation, snapshot the pre-handle authorized context (so behavior-injected
	 * data never breaks PolicyGate::isCoveredByParent()), and execute inside BehaviorResolver::run().
	 *
	 * @template T
	 * @param Closure(OperationContext): T $execute Receives the pre-handle authorized snapshot
	 * @return T
	 */
	public function run(
		OperationContext $context,
		Closure $execute,
		bool $authorize = true,
	): mixed {
		if ($authorize) {
			$this->authorization->authorize($context);
		}
		$authorized = clone $context;

		return $this->behaviors->run($context, static fn (): mixed => $execute($authorized));
	}

	/**
	 * Flush a staged {@see Session} once with {@see FlushHooks}, optional early draft validation
	 * (after behavior transforms), optional beforeCommit receipt validation (after generated keys),
	 * and post-commit/rollback behavior dispatch.
	 *
	 * Post-commit observer failures (including endFlush) never trigger rollback cleanup for
	 * already-committed artifacts.
	 */
	public function flush(
		Session $session,
		WriteScopePlan $plan,
		bool $validateDraft = false,
		?WriteValidatorInterface $validator = null,
	): FlushResult {
		$effectiveValidator = $validator ?? $this->validator;
		$hooks = new FlushHooks($this->behaviors, $plan, $validateDraft ? $effectiveValidator : null);
		$committed = false;

		try {
			$session->sync();
			$hooks->beforeFlush($session);

			return $session->flush(
				transformer: $hooks,
				beforeCommit: static function (FlushResult $result) use ($hooks, $effectiveValidator): void {
					$hooks->beforeCommit($result);
					$effectiveValidator?->validateFlushResult($result);
				},
				afterCommit: static function (FlushResult $result) use (&$committed, $hooks): void {
					$committed = true;
					$hooks->afterCommit($result);
				},
			);
		} catch (Throwable $exception) {
			if (! $committed) {
				$hooks->afterRollback($exception);
			}

			throw $exception;
		}
	}
}
