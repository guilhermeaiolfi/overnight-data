<?php

declare(strict_types=1);

namespace ON\Data\Repository;

use Closure;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushPlanTransformerInterface;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Session;
use ON\Data\Policy\PolicyGate;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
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
		OperationContext $rootContext,
		ScopeContext|ScopeSet $scopes,
		bool $validateDraft = false,
		?WriteValidatorInterface $validator = null,
	): FlushResult {
		$effectiveValidator = $validator ?? $this->validator;
		$hooks = new FlushHooks($this->behaviors, $rootContext, $scopes);
		$transformer = $validateDraft && $effectiveValidator !== null
			? $this->wrapDraftValidation($hooks, $effectiveValidator)
			: $hooks;

		$committed = false;

		try {
			$session->sync();
			$hooks->beforeFlush($session);

			$result = $session->flush(
				transformer: $transformer,
				beforeCommit: $effectiveValidator !== null
					? static function (FlushResult $flushResult) use ($effectiveValidator): void {
						$effectiveValidator->validateFlushResult($flushResult);
					}
				: null,
				afterCommit: static function () use (&$committed): void {
					$committed = true;
				},
			);
		} catch (Throwable $exception) {
			if (! $committed) {
				$hooks->afterRollback($exception);
			}

			throw $exception;
		}

		$hooks->afterCommit($result);

		return $result;
	}

	private function wrapDraftValidation(
		FlushPlanTransformerInterface $inner,
		WriteValidatorInterface $validator,
	): FlushPlanTransformerInterface {
		return new readonly class ($inner, $validator) implements FlushPlanTransformerInterface {
			public function __construct(
				private FlushPlanTransformerInterface $inner,
				private WriteValidatorInterface $validator,
			) {
			}

			public function transform(FlushDraft $draft): void
			{
				$this->inner->transform($draft);
				$this->validator->validateDraft($draft);
			}
		};
	}
}
