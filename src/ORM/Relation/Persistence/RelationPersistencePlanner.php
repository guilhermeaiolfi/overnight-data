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

	public function validate(SessionContext $session): void
	{
		$this->buildValidatedPlan($session);
	}

	public function plan(SessionContext $session): RelationPersistenceResult
	{
		[$context, $changed, $planned] = $this->buildValidatedPlan($session);
		$context->apply();

		return new RelationPersistenceResult(
			$changed,
			$context->getCommands()->getAll(),
			$context->getRecordDependencies(),
			$planned,
		);
	}

	/**
	 * @return array{
	 *     0: PersistenceContext,
	 *     1: list<RelationStateInterface>,
	 *     2: list<array{0: RelationPersistencePlannerInterface, 1: RelationInterface, 2: RelationStateInterface}>
	 * }
	 */
	private function buildValidatedPlan(SessionContext $session): array
	{
		$changed = $session->getRelations()->getChanged();
		$context = new PersistenceContext($session, new CommandBuffer());
		$planned = [];

		foreach ($changed as $change) {
			$relation = $this->resolveRelation($change);
			$planner = self::resolvePlanner($relation);

			$planner->plan($context, $relation, $change);
			$planned[] = [$planner, $relation, $change];
		}

		if ($changed !== []) {
			$this->validator->validate($context);
		}

		return [$context, $changed, $planned];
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
