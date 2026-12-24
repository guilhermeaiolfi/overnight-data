<?php

declare(strict_types=1);

namespace ON\Data\ORM\Execution;

use function array_shift;
use Closure;
use function count;
use function get_debug_type;
use function is_object;
use function json_encode;
use const JSON_THROW_ON_ERROR;
use LogicException;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Behavior\FieldGenerators;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\Enrichment;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Hook\FailureHook;
use ON\Data\ORM\Hook\FinishHook;
use ON\Data\ORM\Hook\HookDispatcher;
use ON\Data\ORM\Hook\HookRegistry;
use ON\Data\ORM\Hook\OutcomeHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\SessionAccess;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Planning\ValueRef;
use ON\Data\ORM\Reconciliation\PublishedRecordChanges;
use ON\Data\Support\ServiceResolverInterface;
use ON\Database\Database;
use ON\Database\Exception\TransactionException;
use RuntimeException;
use function spl_object_id;
use Throwable;
use function var_export;
use WeakMap;

/** Runs each flush attempt through a top-level transaction and its confirmation hooks. */
final class FlushExecutor
{
	/** @var list<Throwable> Secondary failures that did not replace the primary error. */
	public array $secondaryErrors = [];

	private bool $indeterminate = false;
	private readonly StorageValues $storage;

	public function __construct(
		private readonly Database $database,
		private readonly ?SessionAccess $access = null,
		?ConversionGateway $gateway = null,
		private readonly ?BehaviorResolver $behaviors = null,
	) {
		$this->storage = new StorageValues($gateway ?? ConversionGateway::createDefault());
	}

	public function isIndeterminate(): bool
	{
		return $this->indeterminate;
	}

	/** @internal */
	public function assertIdleConnection(): void
	{
		if ($this->database->connection()->isInTransaction() !== false) {
			throw new LogicException('Flush requires a top-level transaction on an idle connection.');
		}
	}

	/**
	 * @param ?Closure(): void $onCommitted Consumes the confirmed batch before publication.
	 * @param ?Closure(): void $onDiscarded Releases a batch that did not commit, before failure hooks.
	 * @param ?Closure(array<int, array<string, mixed>>): void $validateWrites Validates final values while the write is reversible.
	 * @param ?Closure(PublishedRecordChanges): void $onReconcile Reconciles representations after record publication.
	 * @param ?Closure(Throwable): void $onReconciliationFailed Handles publication or reconciliation failure after commit.
	 */
	public function execute(
		Attempt $attempt,
		bool $forceRollback = false,
		?HookRegistry $hooks = null,
		?ServiceResolverInterface $services = null,
		?Closure $onReconcile = null,
		?Closure $onCommitted = null,
		?Closure $onReconciliationFailed = null,
		?Closure $validateWrites = null,
		?Closure $onDiscarded = null,
	): bool {
		if ($this->indeterminate) {
			throw new LogicException('Transaction outcome is indeterminate. Verify the database and open a new Session.');
		}
		$this->secondaryErrors = [];

		$publication = new RecordPublication($this->database, $attempt, $this->storage);
		$executor = new CommandExecutor($this->database, $attempt, $publication, $this->access, $this->storage);
		/** @var WeakMap<Command, FieldGenerators> $generators */
		$generators = new WeakMap();
		$rollback = $forceRollback ? new RuntimeException('Forced rollback.') : null;
		$callbackStarted = false;
		$stage = 'execution';
		$releaseIsolation = null;

		try {
			$this->assertIdleConnection();
			$attempt->setObservedFieldReader($publication->readObservedField(...));
			$releaseIsolation = $attempt->records()?->isolateUnpublishedWrites($publication->assertIdentityAvailable(...));

			$this->database->transaction(function () use ($attempt, $hooks, $services, $validateWrites, $publication, $executor, $generators, $rollback, &$callbackStarted, &$stage): void {
				$callbackStarted = true;
				/** @var WeakMap<Command, true> $executed */
				$executed = new WeakMap();
				$stage = 'planning';
				$pending = $this->prepareRound($attempt, $hooks, $generators, $publication->workingValues());

				while ($pending !== []) {
					$stage = 'planning';
					$attempt->checkRelations($this->access);
					$ordered = CommandOrderer::sort($pending, $executed);
					if ($this->behaviors !== null) {
						$checkedCollections = [];
						foreach ($ordered as $command) {
							$collection = $command->collection();
							$name = $collection->getName();
							if (! isset($checkedCollections[$name])) {
								$this->behaviors->assertSupportsSessionWrites($collection, $hooks?->installFor($name) ?? []);
								$checkedCollections[$name] = true;
							}
						}
					}

					$stage = 'execution';
					foreach ($ordered as $command) {
						$executed[$command] = true;

						$outcome = $executor->execute($command, $hooks, $generators[$command] ?? null);
						unset($generators[$command]);

						if ($hooks !== null) {
							$handlers = $hooks->handlersFor(ExecutionHook::After, $command->collection()->getName());
							AfterExecution::dispatch($handlers, $outcome, $attempt);
						}
					}

					$stage = 'planning';
					$attempt->planScheduled($hooks, $services);
					$pending = $this->prepareRound($attempt, $hooks, $generators, $publication->workingValues());
				}

				$stage = 'before_commit';
				$this->dispatchBeforeCommit($attempt, $hooks, $validateWrites, $publication);

				if ($rollback !== null) {
					$stage = 'rollback';

					throw $rollback;
				}

				$stage = 'commit';
			});
		} catch (Throwable $e) {
			$this->indeterminate = $callbackStarted && $e instanceof TransactionException && $e->indeterminate;
			$rolledBack = $callbackStarted && ! $this->indeterminate;
			if ($e instanceof TransactionException && $e->rollbackFailure !== null) {
				$this->secondaryErrors[] = $e->rollbackFailure;
			}
			if (! $this->indeterminate) {
				$releaseIsolation?->__invoke();
				$releaseIsolation = null;

				try {
					$onDiscarded?->__invoke();
				} catch (Throwable $secondary) {
					$this->secondaryErrors[] = $secondary;
				}
			}

			try {
				if ($hooks !== null) {
					$this->dispatchFailureLifecycle($hooks, $attempt, $e, $stage, $rolledBack);
				}
			} finally {
				$releaseIsolation?->__invoke();
			}

			if ($rolledBack && $e === $rollback) {
				return false;
			}

			throw $e;
		} finally {
			$attempt->setObservedFieldReader(null);
		}

		return $this->completeCommit($attempt, $publication, $hooks, $onCommitted, $onReconcile, $onReconciliationFailed, $releaseIsolation);
	}

	/**
	 * @param ?Closure(): void $onCommitted
	 * @param ?Closure(PublishedRecordChanges): void $onReconcile
	 * @param ?Closure(Throwable): void $onReconciliationFailed
	 * @param ?Closure(): void $releaseIsolation
	 */
	private function completeCommit(
		Attempt $attempt,
		RecordPublication $publication,
		?HookRegistry $hooks,
		?Closure $onCommitted,
		?Closure $onReconcile,
		?Closure $onReconciliationFailed,
		?Closure $releaseIsolation,
	): bool {
		$postCommitError = null;
		$observerErrors = [];
		$reconciled = false;
		$cols = $attempt->participatingCollections();

		try {
			try {
				$onCommitted?->__invoke();
				if ($hooks !== null) {
					$handlers = $hooks->handlersForAttempt(ReportHook::BeforeReconciliation, $cols);
					$observerErrors = HookDispatcher::dispatchBestEffort($handlers, [$attempt->outcomes()], $attempt);
				}
			} finally {
				$releaseIsolation?->__invoke();
			}

			$publishedFields = $publication->publish();
			$onReconcile?->__invoke(new PublishedRecordChanges($publishedFields, $attempt->appliedUnlinks()));
			$reconciled = true;
		} catch (Throwable $e) {
			$postCommitError = $e;

			try {
				$onReconciliationFailed?->__invoke($e);
			} catch (Throwable $secondary) {
				$this->secondaryErrors[] = $secondary;
			}
		}

		if ($hooks !== null && $reconciled) {
			foreach ([ReportHook::AfterReconciliation, ReportHook::Committed] as $point) {
				$handlers = $hooks->handlersForAttempt($point, $cols);
				$observerErrors = [...$observerErrors, ...HookDispatcher::dispatchObservers($handlers, [$attempt->outcomes()], $attempt)];
			}
		}

		$postCommitError ??= array_shift($observerErrors);
		$this->secondaryErrors = [...$observerErrors, ...$this->secondaryErrors];

		if ($hooks !== null && $postCommitError !== null) {
			$failHandlers = $hooks->handlersForAttempt(FailureHook::Failed, $cols);
			$this->secondaryErrors = [...$this->secondaryErrors, ...HookDispatcher::dispatchBestEffort($failHandlers, [$postCommitError, 'post_commit', $attempt->outcomes()], $attempt)];
		}

		if ($hooks !== null) {
			$finishHandlers = $hooks->handlersForAttempt(FinishHook::Finished, $cols);
			$this->secondaryErrors = [...$this->secondaryErrors, ...HookDispatcher::dispatchBestEffort($finishHandlers, [true, $postCommitError, $attempt->outcomes()], $attempt)];
		}

		if ($postCommitError !== null) {
			throw new PostCommitException($postCommitError, $reconciled);
		}

		return true;
	}

	/** @param ?Closure(array<int, array<string, mixed>>): void $validateWrites */
	private function dispatchBeforeCommit(
		Attempt $attempt,
		?HookRegistry $hooks,
		?Closure $validateWrites,
		RecordPublication $publication,
	): void {
		$changes = $validateWrites === null ? [] : $publication->valuesForValidation();
		$validateWrites?->__invoke($changes);

		$handlers = $hooks?->handlersForAttempt(ReportHook::BeforeCommit, $attempt->participatingCollections()) ?? [];
		if ($handlers !== []) {
			HookDispatcher::dispatch($handlers, [$attempt->outcomes()], $attempt);
			// BeforeCommit can attach more writable projections.
			$validateWrites?->__invoke($changes);
		}
	}

	/**
	 * @param WeakMap<Command, FieldGenerators> $generators
	 * @param array<int, array<string, mixed>> $workingValues
	 * @return list<Command>
	 */
	private function prepareRound(
		Attempt $attempt,
		?HookRegistry $hooks,
		WeakMap $generators,
		array $workingValues,
	): array {
		return $attempt->preparePendingCommands(function (Command $cmd) use ($attempt, $hooks, $generators, $workingValues): void {
			if ($cmd->isFrozen()) {
				throw new LogicException('A planned command cannot be frozen before enrichment.');
			}
			$fields = new FieldGenerators($cmd);
			$cmd->captureAuthorizedValues();
			$handlers = $hooks?->handlersFor(CommandHook::Enrich, $cmd->collection()->getName()) ?? [];
			Enrichment::dispatch(
				[...$handlers, ...$fields->handlers($workingValues)],
				$cmd,
				$attempt,
				static fn (): string => self::commandFingerprint($cmd),
			);
			$cmd->freeze();
			if ($fields->hasDeferredWork() || $fields->databaseColumns() !== []) {
				$generators[$cmd] = $fields;
			}
		});
	}

	private static function commandFingerprint(Command $cmd): string
	{
		$vals = [];
		foreach ($cmd->values->all() as $k => $v) {
			$vals[$k] = $v instanceof ValueRef
				? 'ref:' . spl_object_id($v->record) . ':' . $v->fieldName()
				: (is_object($v) ? 'obj:' . spl_object_id($v) : get_debug_type($v) . ':' . var_export($v, true));
		}

		return json_encode([
			'v' => $vals,
			'c' => $cmd->conditions()->count(),
			'd' => count($cmd->dependencies()),
			'r' => $cmd->returning->all(),
		], JSON_THROW_ON_ERROR);
	}

	private function dispatchFailureLifecycle(
		HookRegistry $hooks,
		Attempt $attempt,
		Throwable $cause,
		string $stage,
		bool $rolledBack,
	): void {
		$cols = $attempt->participatingCollections();
		if ($rolledBack || $this->indeterminate) {
			$event = $rolledBack ? OutcomeHook::RolledBack : OutcomeHook::Indeterminate;
			$rbHandlers = $hooks->handlersForAttempt($event, $cols);
			$this->secondaryErrors = [...$this->secondaryErrors, ...HookDispatcher::dispatchBestEffort($rbHandlers, [$cause, $attempt->outcomes()], $attempt)];
		}

		$failHandlers = $hooks->handlersForAttempt(FailureHook::Failed, $cols);
		$this->secondaryErrors = [...$this->secondaryErrors, ...HookDispatcher::dispatchBestEffort($failHandlers, [$cause, $stage, $attempt->outcomes()], $attempt)];

		$finishHandlers = $hooks->handlersForAttempt(FinishHook::Finished, $cols);
		$this->secondaryErrors = [...$this->secondaryErrors, ...HookDispatcher::dispatchBestEffort($finishHandlers, [false, $cause, $attempt->outcomes()], $attempt)];
	}
}
