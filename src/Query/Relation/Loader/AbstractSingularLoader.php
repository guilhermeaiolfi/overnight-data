<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use Closure;
use ON\Data\Query\Relation\Load;
use ON\Data\Query\Relation\LoadStrategy;

abstract class AbstractSingularLoader extends AbstractLoader
{
	public const bool FOLLOWS_KEYS = true;

	public function fetch(Load $branch): ?Closure
	{
		$runtime = $branch->sql;
		$relation = $branch->selection;

		if (
			$runtime->strategy($branch, LoadStrategy::JOIN) === LoadStrategy::SEPARATE_QUERY
			|| ($relation->getStrategy() === null && $relation->getConditions() !== [])
		) {
			return $this->configureSeparateQuery($branch, $this->loadData(...));
		}

		$this->assertNoJoinedSelectionOptions($branch);
		$runtime->join($branch);
		$this->requireKeys($branch);
		if ($branch->store->observations->isObserving() && $this->observesTargetSlice()) {
			return $this->observeJoinedSlices(...);
		}

		return null;
	}

	private function observeJoinedSlices(Load $branch): void
	{
		$pairing = $branch->selection->getRelationPath()->ownerKeyPairing();
		$references = $branch->parent->getDistinctKeyValues($pairing->getLeftFields());
		$this->observeSlicesByReferences($branch, $pairing, $branch->getCollection(), $references);
	}

	protected function loadData(Load $branch): void
	{

		$this->applySeparateQueryOptions($branch);
		$this->executeSeparateByReferences(
			$branch,
			$branch->selection->getRelationPath()->ownerKeyPairing(),
			observeSliceCollection: $this->observesTargetSlice() ? $branch->getCollection() : null,
		);
	}

	protected function observesTargetSlice(): bool
	{
		return true;
	}
}
