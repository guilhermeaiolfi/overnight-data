<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use InvalidArgumentException;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Persistence\CommandBuffer;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Persistence\PersistencePlanValidator;
use ON\Data\ORM\Record\RecordAssignmentLog;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\SessionContext;

final class RelationPersistencePlanner
{
	public function __construct(
		private readonly PersistencePlanValidator $validator = new PersistencePlanValidator(),
	) {
	}

	public static function resolvePlanner(RelationInterface $relation): RelationPersistencePlannerInterface
	{
		try {
			$plannerClass = $relation->getPersistencePlanner();
		} catch (InvalidArgumentException $exception) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' has an invalid persistence planner.",
				$relation->getName(),
			), 0, $exception);
		}

		if ($plannerClass === null) {
			throw new RelationPersistenceException(sprintf(
				"Changed relation '%s' has no configured persistence planner.",
				$relation->getName(),
			));
		}

		$planner = new $plannerClass();
		if (! $planner instanceof RelationPersistencePlannerInterface) {
			throw new RelationPersistenceException(sprintf(
				"Relation persistence planner '%s' must implement %s.",
				$plannerClass,
				RelationPersistencePlannerInterface::class,
			));
		}

		return $planner;
	}

	public function plan(SessionContext $session): RelationPersistenceResult
	{
		$changed = $session->getRelations()->getChanged();
		if ($changed === []) {
			return new RelationPersistenceResult([], []);
		}

		$context = new PersistenceContext($session, new CommandBuffer());
		if ($this->validator->observesAssignments()) {
			$assignmentLog = new RecordAssignmentLog();

			return $session->getRecords()->observeAssignments(
				$assignmentLog,
				fn (): RelationPersistenceResult => $this->planChanges($context, $changed, $assignmentLog),
			);
		}

		return $this->planChanges($context, $changed);
	}

	/** @param list<RelationStateInterface> $changed */
	private function planChanges(
		PersistenceContext $context,
		array $changed,
		?RecordAssignmentLog $assignmentLog = null,
	): RelationPersistenceResult {
		$planned = [];

		foreach ($changed as $change) {
			$relation = $this->resolveRelation($change);
			$planner = self::resolvePlanner($relation);

			$assignmentLog?->nextSource();
			$planner->plan($context, $relation, $change);
			$planned[] = [$planner, $relation, $change];
		}

		$this->validator->validate($context);

		return new RelationPersistenceResult(
			$changed,
			$context->getCommands()->getAll(),
			$context->getRecordDependencies(),
			$planned,
		);
	}

	private function resolveRelation(RelationStateInterface $change): RelationInterface
	{
		$relations = $change->getOwner()->getCollection()->getRelations();
		if (! $relations->has($change->getRelationName())) {
			throw new RelationPersistenceException(sprintf(
				"Changed relation '%s' has no relation definition.",
				$change->getRelationName()
			));
		}

		try {
			return $relations->get($change->getRelationName());
		} catch (RelationException $exception) {
			throw new RelationPersistenceException(sprintf(
				"Changed relation '%s' has no relation definition.",
				$change->getRelationName()
			), 0, $exception);
		}
	}
}
