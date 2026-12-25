<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\Relation\LoadStrategy;
use ON\Data\Query\Relation\RelationLoadBranch;

abstract class AbstractSingularLoader extends AbstractLoader
{
	public function getDefaultLoadStrategy(): LoadStrategy
	{
		return LoadStrategy::JOIN;
	}

	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();

		if (
			$runtime->getLoadStrategy($branch) === LoadStrategy::SEPARATE_QUERY
			|| ($relation->getStrategy() === null && $relation->getConditions() !== [])
		) {
			$this->configureSeparateQuery($branch, $runtime, $this->loadData(...));

			return;
		}

		$this->assertNoJoinedSelectionOptions($branch);
		$queryRelation = $runtime->getQueryRelation($branch);
		$source = $this->join($queryRelation);
		$runtime->setQueryContext($branch, $queryRelation->getQuery(), $source, $queryRelation);
		$this->collectByKeyPairing($branch, $runtime);
		if ($runtime->isObserving() && $this->observesTargetSlice()) {
			$runtime->continueWith($branch, $this->observeJoinedSlices(...));
		}
	}

	private function observeJoinedSlices(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$pairing = $branch->getRelationRef()->getRelationPath()->ownerKeyPairing();
		$references = $branch->getParent()->getDistinctKeyValues($pairing->getLeftFields());
		$this->observeSlicesByReferences($branch, $runtime, $pairing, $branch->getCollection(), $references);
	}

	protected function loadData(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$this->applySeparateQueryOptions($branch);
		$this->executeSeparateByReferences(
			$branch,
			$runtime,
			$branch->getRelationRef()->getRelationPath()->ownerKeyPairing(),
			observeSliceCollection: $this->observesTargetSlice() ? $branch->getCollection() : null,
		);
	}

	protected function observesTargetSlice(): bool
	{
		return true;
	}
}
