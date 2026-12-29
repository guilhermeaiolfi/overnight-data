<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use function array_map;
use function array_slice;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Hook\HookRegistry;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Relation\Planning\RelationMutation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\Query\Relation\Loader\LoaderResolver;
use ON\Data\Query\Relation\Loader\MatchesByKeyInterface;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Record\RecordIndexInterface;
use ON\Data\Record\RecordNavigatorInterface;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Data\Support\ServiceResolverInterface;
use RuntimeException;
use function sprintf;
use function usort;

final class RelationDispatcher
{
	/**
	 * @param list<int|string> $ownerKeyValues
	 * @return array{members: list<Record>, coverage: RelationCoverage}
	 */
	public static function loadInto(
		RelationInterface $relation,
		array $ownerKeyValues,
		SelectQuery $query,
		?Record $owner,
		RecordStore $memory,
	): array {
		return $memory->atomic(static fn () => $query->fetchRelationByKey(
			$relation->getName(),
			$ownerKeyValues,
			$owner?->key(),
			$memory,
		));
	}

	/** @return array{members: list<Record>, coverage: RelationCoverage} */
	public static function navigate(
		RelationInterface $relation,
		Record $owner,
		RecordIndexInterface $memory,
		ServiceResolverInterface $services,
	): array {
		$loader = LoaderResolver::loaderClass($relation);
		if ($loader !== null && is_a($loader, RecordNavigatorInterface::class, true)) {
			$navigator = $services->resolve($loader);
			if (! $navigator instanceof RecordNavigatorInterface) {
				throw new RuntimeException("Loader for '{$relation->getName()}' must resolve to a record navigator.");
			}

			return $navigator->navigate($relation, $owner, $memory);
		}

		$links = $loader !== null && is_a($loader, MatchesByKeyInterface::class, true) ? $relation->getRelationPath()->navigationPath() : [];

		return $memory->followPath($owner, $links);
	}

	/** @param list<ChangeSet> $changeSets */
	public static function planRound(
		array $changeSets,
		int $roundStart,
		Attempt $attempt,
		?HookRegistry $hooks,
		?ServiceResolverInterface $services,
	): void {
		$replacements = [];
		foreach (['unlink', 'link', 'replace'] as $phase) {
			foreach ($changeSets as $change) {
				$owner = $change->record();
				if ($owner === null) {
					continue;
				}
				$owner = $attempt->canonical($owner);
				foreach ($change->relations() as $delta) {
					$matches = match ($phase) {
						'unlink' => $delta instanceof RelationLink && $delta->action === 'unlink',
						'link' => $delta instanceof RelationLink && $delta->action === 'link',
						'replace' => $delta instanceof RelationReplace,
					};
					if (! $matches) {
						continue;
					}

					if (! $owner->collection->hasRelation($delta->relation)) {
						throw new RuntimeException("Unknown relation '{$owner->collection->getName()}.{$delta->relation}'.");
					}
					$rel = $owner->collection->getRelation($delta->relation);
					$mutation = match (true) {
						$delta instanceof RelationReplace => RelationMutation::replace($owner, array_map($attempt->canonical(...), $delta->targets), $delta),
						$delta->action === 'link' => RelationMutation::link($owner, $attempt->canonical($delta->target), source: $delta),
						default => RelationMutation::unlink($owner, $attempt->canonical($delta->target), $delta),
					};

					if ($delta instanceof RelationReplace && $delta->submissionPhase !== null) {
						$replacements[] = [$rel, $mutation, $delta->submissionPhase];
					} else {
						$attempt->recordPlannedRelation($rel, $mutation);
						self::plan($rel, $mutation, $attempt, $services);
					}
				}
			}
		}

		usort($replacements, static fn (array $a, array $b): int => $a[2] <=> $b[2]);
		foreach ($replacements as [$relation, $mutation]) {
			$attempt->recordPlannedRelation($relation, $mutation);
			self::plan($relation, $mutation, $attempt, $services);
		}

		KnownInverses::observe($changeSets, array_slice($attempt->commands(), $roundStart), $attempt, $hooks);
	}

	public static function plan(
		RelationInterface $relation,
		RelationMutation $mutation,
		Attempt $attempt,
		?ServiceResolverInterface $services = null,
	): void {
		$planner = RelationMetadataResolver::plannerFor($relation, $services)
			?? throw new RuntimeException(sprintf(
				"Relation '%s.%s' (%s) is read-only or has no configured planner.",
				relationOwnerCollection($relation)->getName(),
				$relation->getName(),
				$relation::class,
			));

		$owner = $attempt->canonical($mutation->owner);
		$targets = array_map($attempt->canonical(...), $mutation->targets);
		if ($owner !== $mutation->owner || $targets !== $mutation->targets) {
			$mutation = new RelationMutation($mutation->action, $owner, $targets, $mutation->payload, $mutation->source);
		}

		$planner->plan($relation, $mutation, $attempt);
	}
}
