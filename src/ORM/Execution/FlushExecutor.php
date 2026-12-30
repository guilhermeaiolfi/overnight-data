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
use ON\Data\ORM\Reconciliation\PublishedRecordChanges;
use ON\Data\Record\RecordStore;
use ON\Data\Record\ValueRef;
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
	private readonly ConversionGateway $gateway;

	public function __construct(
		private readonly Database $database,
		private readonly ?SessionAccess $access = null,
		?ConversionGateway $gateway = null,
		private readonly ?BehaviorResolver $behaviors = null,
	) {
		$this->storage = new StorageValues($this->gateway = $gateway ?? ConversionGateway::createDefault());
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
	 * @param ?Closure(): void $onCommitted Consumes the confirmed batch before observers run.
	 * @param ?Closure(): void $onDiscarded Releases a batch that did not commit, before failure hooks.
	 * @param ?Closure(PublishedRecordChanges): void $onReconcile Reconciles representations after record publication.
	 * @param ?Closure(Throwable): void $onReconciliationFailed Handles reconciliation failure after commit.
	 */
	public function execute(
		Attempt $attempt,
		bool $forceRollback = false,
		?HookRegistry $hooks = null,
		?ServiceResolverInterface $services = null,
		?Closure $onReconcile = null,
		?Closure $onCommitted = null,
		?Closure $onReconciliationFailed = null,
		?Closure $onDiscarded = null,
	): bool {
		if ($this->indeterminate) {
			throw new LogicException('Transaction outcome is indeterminate. Verify the database and open a new Session.');
		}
		$this->secondaryErrors = [];

		$rollback = $forceRollback ? new RuntimeException('Forced rollback.') : null;
		$callbackStarted = false;
		$stage = 'execution';

		try {
			$this->assertIdleConnection();
			$execute = function (?RecordStore $working) use ($attempt, $hooks, $services, $rollback, &$callbackStarted, &$stage): array {
				$callbackStarted = true;
				$publication = new RecordPublication($this->database, $attempt, $this->storage, $working);
				$attempt->setReferenceResolver($publication->resolve(...));
				$executor = new CommandExecutor($this->database, $attempt, $publication, $this->access, $this->storage);
				/** @var WeakMap<Command, FieldGenerators> $generators */
				$generators = new WeakMap();
				/** @var WeakMap<Command, true> $executed */
				$executed = new WeakMap();
				$stage = 'planning';
				$pending = $this->prepareRound($attempt, $hooks, $generators, $publication->getWorkingValues());

				while ($pending !== []) {
					$stage = 'planning';
					$attempt->checkRelations($this->access);
					$ordered = CommandOrderer::sort($pending, $executed);
					if ($this->behaviors !== null) {
						$checkedCollections = [];
						foreach ($ordered as $command) {
							$collection = $command->getCollection();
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
							$handlers = $hooks->handlersFor(ExecutionHook::After, $command->getCollection()->getName());
							AfterExecution::dispatch($handlers, $outcome, $attempt);
						}
					}

					$stage = 'planning';
					$attempt->planScheduled($hooks, $services);
					$pending = $this->prepareRound($attempt, $hooks, $generators, $publication->getWorkingValues());
				}

				$stage = 'execution';
				$fields = $publication->apply();

				$stage = 'before_commit';
				$handlers = $hooks?->handlersForAttempt(ReportHook::BeforeCommit, $attempt->participatingCollections()) ?? [];
				if ($handlers !== []) {
					HookDispatcher::dispatch($handlers, [$attempt->getOutcomes()], $attempt);
				}

				if ($rollback !== null) {
					$stage = 'rollback';

					throw $rollback;
				}

				$stage = 'commit';

				return $fields;
			};

			$transaction = fn (?RecordStore $working): array => $this->database->transaction(static fn () => $execute($working));
			$publishedFields = $attempt->recordStore === null
				? $transaction(null)
				: $attempt->recordStore->transaction($transaction);
		} catch (Throwable $e) {
			$this->indeterminate = $callbackStarted && $e instanceof TransactionException && $e->indeterminate;
			$rolledBack = $callbackStarted && ! $this->indeterminate;
			if ($e instanceof TransactionException && $e->rollbackFailure !== null) {
				$this->secondaryErrors[] = $e->rollbackFailure;
			}
			if (! $this->indeterminate) {
				try {
					$onDiscarded?->__invoke();
				} catch (Throwable $secondary) {
					$this->secondaryErrors[] = $secondary;
				}
			}

			$guard = $this->indeterminate ? $attempt->recordStore : null;
			$guard?->lock();

			try {
				if ($hooks !== null) {
					$this->dispatchFailureLifecycle($hooks, $attempt, $e, $stage, $rolledBack);
				}
			} finally {
				$guard?->unlock();
			}

			if ($rolledBack && $e === $rollback) {
				return false;
			}

			throw $e;
		} finally {
			$attempt->setReferenceResolver(null);
		}

		return $this->completeCommit($attempt, $publishedFields, $hooks, $onCommitted, $onReconcile, $onReconciliationFailed);
	}

	/**
	 * @param array<array-key, array<string, true>> $publishedFields
	 * @param ?Closure(): void $onCommitted
	 * @param ?Closure(PublishedRecordChanges): void $onReconcile
	 * @param ?Closure(Throwable): void $onReconciliationFailed
	 */
	private function completeCommit(
		Attempt $attempt,
		array $publishedFields,
		?HookRegistry $hooks,
		?Closure $onCommitted,
		?Closure $onReconcile,
		?Closure $onReconciliationFailed,
	): bool {
		$postCommitError = null;
		$observerErrors = [];
		$reconciled = false;
		$cols = $attempt->participatingCollections();

		try {
			$attempt->recordStore?->lock();

			try {
				$onCommitted?->__invoke();
				if ($hooks !== null) {
					$handlers = $hooks->handlersForAttempt(ReportHook::BeforeReconciliation, $cols);
					$observerErrors = HookDispatcher::dispatchBestEffort($handlers, [$attempt->getOutcomes()], $attempt);
				}
			} finally {
				$attempt->recordStore?->unlock();
			}

			$onReconcile?->__invoke(new PublishedRecordChanges($publishedFields, $attempt->appliedUnlinks(), $attempt));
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
				$observerErrors = [...$observerErrors, ...HookDispatcher::dispatchObservers($handlers, [$attempt->getOutcomes()], $attempt)];
			}
		}

		$postCommitError ??= array_shift($observerErrors);
		$this->secondaryErrors = [...$observerErrors, ...$this->secondaryErrors];

		if ($hooks !== null && $postCommitError !== null) {
			$failHandlers = $hooks->handlersForAttempt(FailureHook::Failed, $cols);
			$this->secondaryErrors = [...$this->secondaryErrors, ...HookDispatcher::dispatchBestEffort($failHandlers, [$postCommitError, 'post_commit', $attempt->getOutcomes()], $attempt)];
		}

		if ($hooks !== null) {
			$finishHandlers = $hooks->handlersForAttempt(FinishHook::Finished, $cols);
			$this->secondaryErrors = [...$this->secondaryErrors, ...HookDispatcher::dispatchBestEffort($finishHandlers, [true, $postCommitError, $attempt->getOutcomes()], $attempt)];
		}

		if ($postCommitError !== null) {
			throw new PostCommitException($postCommitError, $reconciled);
		}

		return true;
	}

	/**
	 * @param WeakMap<Command, FieldGenerators> $generators
	 * @param array<array-key, array<string, mixed>|null> $workingValues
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
			$fields = new FieldGenerators($cmd, $this->gateway);
			$cmd->captureAuthorizedValues();
			$handlers = $hooks?->handlersFor(CommandHook::Enrich, $cmd->getCollection()->getName()) ?? [];
			Enrichment::dispatch(
				[...$handlers, ...$fields->handlers($workingValues)],
				$cmd,
				$attempt,
				static fn (): string => self::commandFingerprint($cmd),
			);
			$cmd->freeze();
			if ($fields->hasDeferredWork() || $fields->databaseFields() !== []) {
				$generators[$cmd] = $fields;
			}
		});
	}

	private static function commandFingerprint(Command $cmd): string
	{
		$vals = [];
		foreach ($cmd->values->getAll() as $k => $v) {
			$vals[$k] = $v instanceof ValueRef
				? 'ref:' . $v->record->getIdentity() . ':' . $v->getFieldName()
				: (is_object($v) ? 'obj:' . spl_object_id($v) : get_debug_type($v) . ':' . var_export($v, true));
		}

		return json_encode([
			'v' => $vals,
			'c' => $cmd->getConditions()->count(),
			'd' => count($cmd->getDependencies()),
			'r' => $cmd->returning->getAll(),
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
			$this->secondaryErrors = [...$this->secondaryErrors, ...HookDispatcher::dispatchBestEffort($rbHandlers, [$cause, $attempt->getOutcomes()], $attempt)];
		}

		$failHandlers = $hooks->handlersForAttempt(FailureHook::Failed, $cols);
		$this->secondaryErrors = [...$this->secondaryErrors, ...HookDispatcher::dispatchBestEffort($failHandlers, [$cause, $stage, $attempt->getOutcomes()], $attempt)];

		$finishHandlers = $hooks->handlersForAttempt(FinishHook::Finished, $cols);
		$this->secondaryErrors = [...$this->secondaryErrors, ...HookDispatcher::dispatchBestEffort($finishHandlers, [false, $cause, $attempt->getOutcomes()], $attempt)];
	}
}
