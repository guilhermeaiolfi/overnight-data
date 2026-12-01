<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use InvalidArgumentException;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Persistence\CommandBuffer;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\SessionContext;

final class RelationPersistencePlanner
{
	public function plan(SessionContext $session): RelationPersistenceResult
	{
		$changed = $session->getRelations()->getChanged();
		$commands = new CommandBuffer();
		$context = new PersistenceContext($session, $commands);
		$entries = [];
		$describedEffects = [];

		foreach ($changed as $change) {
			$relation = $this->resolveRelation($change);

			try {
				$plannerClass = $relation->getPersistencePlanner();
			} catch (InvalidArgumentException $exception) {
				throw new RelationPersistenceException(sprintf(
					"Relation '%s' has an invalid persistence planner.",
					$change->getRelationName()
				), 0, $exception);
			}

			if ($plannerClass === null) {
				throw new RelationPersistenceException(sprintf(
					"Changed relation '%s' has no configured persistence planner.",
					$change->getRelationName()
				));
			}

			$planner = new $plannerClass();
			if (! $planner instanceof RelationPersistencePlannerInterface) {
				throw new RelationPersistenceException(sprintf(
					"Relation persistence planner '%s' must implement %s.",
					$plannerClass,
					RelationPersistencePlannerInterface::class
				));
			}

			if ($planner instanceof RelationEffectDescriberInterface) {
				$effects = $planner->describeEffects($session, $relation, $change);
				$entries[] = $effects;
				$describedEffects[] = $effects;

				continue;
			}

			$entries[] = [$planner, $relation, $change];
		}

		if ($describedEffects !== []) {
			(new RelationEffectValidator())->validate($session, $describedEffects);
		}

		foreach ($entries as $entry) {
			if ($entry instanceof RelationPlannedEffects) {
				$entry->applyTo($context);

				continue;
			}

			[$planner, $relation, $change] = $entry;
			$planner->plan($context, $relation, $change);
		}

		return new RelationPersistenceResult($changed, $commands->getAll(), $context->getRecordDependencies());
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
