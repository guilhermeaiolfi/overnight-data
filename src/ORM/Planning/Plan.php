<?php

declare(strict_types=1);

namespace ON\Data\ORM\Planning;

use function array_key_last;
use function in_array;
use function ksort;
use LogicException;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\Record\Record;
use ON\Data\Record\ValueRef;
use ON\Database\Query\Expression\LiteralExpr;
use ON\Database\Query\Expression\ValueExpressionInterface;
use ON\Database\Query\ExprRewriter;
use RuntimeException;
use function spl_object_id;

/** The dependency graph of one flush. Each insert is the producer of its pending target. */
final class Plan
{
	/** @var list<Command> */
	private array $commands = [];
	/** @var array<array-key, Command> */
	private array $producers = [];
	/** @var array<array-key, Command> */
	private array $primary = [];
	private int $cursor = 0;

	public function add(Command $command, ?int $replace = null): void
	{
		if ($replace !== null) {
			$old = $this->commands[$replace];
			if ($old->isFrozen()) {
				throw new LogicException('Cannot replace an already frozen Command.');
			}
			$id = $old->getRecord()?->getIdentity();
			if ($id !== null) {
				if (($this->producers[$id] ?? null) === $old) {
					unset($this->producers[$id]);
				}
				if (($this->primary[$id] ?? null) === $old) {
					unset($this->primary[$id]);
				}
			}
		}

		$this->commands[$replace ?? count($this->commands)] = $command;
		$record = $command->getRecord();
		if ($record === null) {
			return;
		}
		$id = $record->getIdentity();
		if ($command->kind === ChangeOperation::Create) {
			if (isset($this->producers[$id])) {
				throw new LogicException('A pending insert must have a single producing command.');
			}
			$this->producers[$id] = $command;
		}
		if ($replace !== null || ! isset($this->primary[$id]) || $this->primary[$id]->isFrozen()) {
			$this->primary[$id] = $command;
		}
	}

	public function getPrimary(Record $record): ?Command
	{
		return $this->primary[$record->getIdentity()] ?? null;
	}

	public function getProducer(Record $record): ?Command
	{
		return $this->producers[$record->getIdentity()] ?? null;
	}

	/** @return list<Command> */
	public function getCommands(): array
	{
		return $this->commands;
	}

	/** @return list<Command> */
	public function getPending(): array
	{
		return array_slice($this->commands, $this->cursor);
	}

	/**
	 * Order the enriched round by explicit dependencies, targets and field references.
	 * @param array<int, Outcome> $executed Outcomes indexed by command identity.
	 * @return list<Command>
	 */
	public function order(array $executed): array
	{
		$commands = $this->getPending();
		/** @var array<int, list<Command>> $deps */
		$deps = [];
		foreach ($commands as $cmd) {
			if (! $cmd->isFrozen()) {
				throw new LogicException('A dependency plan requires frozen commands.');
			}
			$cmdDeps = $cmd->getDependencies();
			$cmdRecord = $cmd->getRecord();
			if ($cmdRecord !== null && $cmd->kind !== ChangeOperation::Create) {
				$producer = $this->getProducer($cmdRecord);
				if ($producer !== null && $producer !== $cmd && ! in_array($producer, $cmdDeps, true)) {
					$cmdDeps[] = $producer;
				}
			}
			foreach (self::extractValueRefs($cmd) as $ref) {
				$producer = $this->getProducer($ref->record);
				if ($producer !== null && $producer !== $cmd && ! in_array($producer, $cmdDeps, true)) {
					$cmdDeps[] = $producer;
				}
			}
			$deps[spl_object_id($cmd)] = $cmdDeps;
		}

		[$groups, $priorGroups] = self::submissionPrerequisites($commands);
		$completedGroups = [];
		$ordered = [];
		$state = []; // 1 = visiting, 2 = visited

		$visit = static function (Command $cmd) use (&$visit, &$ordered, &$state, &$completedGroups, $deps, $groups, $priorGroups, $executed): void {
			$id = spl_object_id($cmd);
			if (isset($executed[$id]) || ($state[$id] ?? 0) === 2) {
				return;
			}
			if (! isset($deps[$id])) {
				throw new LogicException('An ordering dependency cannot introduce an unplanned command.');
			}
			if (($state[$id] ?? 0) === 1) {
				throw new RuntimeException("Cyclic command dependency detected involving '{$cmd->getCollection()->getName()}'.");
			}
			$state[$id] = 1;
			$prior = $priorGroups[$id] ?? null;
			if ($prior !== null && ! isset($completedGroups[$prior])) {
				foreach ($groups[$prior] as $previous) {
					$visit($previous);
				}
				$completedGroups[$prior] = true;
			}
			foreach ($deps[$id] as $dep) {
				$visit($dep);
			}
			$state[$id] = 2;
			$ordered[] = $cmd;
		};

		foreach ($commands as $cmd) {
			$visit($cmd);
		}

		$this->cursor = count($this->commands);

		return $ordered;
	}

	/**
	 * Order a collection's writes across its submitted replacements and bulk writes.
	 * A whole phase must finish before the next starts, including when a dependency visits it early.
	 *
	 * @param list<Command> $commands
	 * @return array{list<list<Command>>, array<int, int>}
	 */
	private static function submissionPrerequisites(array $commands): array
	{
		$collections = [];
		$collective = [];
		foreach ($commands as $command) {
			$collection = $command->getCollection()->getName();
			$phase = $command->source->getSubmissionPhase();
			if ($phase !== null && $command->source->isCollective()) {
				$collective[$collection] = true;
			}
			foreach ($command->getRealizedItems() as $item) {
				if ($item instanceof RelationReplace && $item->submissionPhase !== null) {
					$collective[$collection] = true;
					$phase = $item->submissionPhase;

					break;
				}
			}
			if ($phase !== null) {
				$collections[$collection][$phase][] = $command;
			}
		}

		$groups = [];
		$priorGroups = [];
		foreach ($collective as $collection => $_) {
			$phases = $collections[$collection];
			ksort($phases);
			$prior = null;
			foreach ($phases as $phase) {
				if ($prior !== null) {
					foreach ($phase as $command) {
						$priorGroups[spl_object_id($command)] = $prior;
					}
				}
				$groups[] = $phase;
				$prior = array_key_last($groups);
			}
		}

		return [$groups, $priorGroups];
	}

	/** @return list<ValueRef> */
	private static function extractValueRefs(Command $cmd): array
	{
		$refs = [];
		foreach ($cmd->values->getAll() as $val) {
			if ($val instanceof ValueRef) {
				$refs[] = $val;
			}
		}
		foreach ($cmd->getAuthorizedValues() as $val) {
			if ($val instanceof ValueRef) {
				$refs[] = $val;
			}
		}
		foreach ($cmd->getAgreements() as [, $val]) {
			if ($val instanceof ValueRef) {
				$refs[] = $val;
			}
		}
		$visit = new ExprRewriter(static function (ValueExpressionInterface $value) use (&$refs): ValueExpressionInterface {
			if ($value instanceof LiteralExpr && $value->value instanceof ValueRef) {
				$refs[] = $value->value;
			}

			return $value;
		});
		foreach ($cmd->getConditions()->getAll() as $cond) {
			$visit->condition($cond);
		}

		return $refs;
	}
}
