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
		if ($branch->sql->isMapped($branch)) {
			return null;
		}
		if ($this->observesTargetSlice()) {
			$branch->observeSlices($this->resolveSliceCoverage($branch));
		}
		$runtime = $branch->sql;
		$relation = $branch->selection;

		if (
			$runtime->strategy($branch, LoadStrategy::JOIN) === LoadStrategy::SEPARATE_QUERY
			|| ($branch->step === 0 && $relation->getStrategy() === null && $relation->getConditions() !== [])
		) {
			return $this->configureSeparateQuery($branch, $this->loadData(...));
		}

		if ($branch->step === 0) {
			$this->assertNoJoinedSelectionOptions($branch);
		}
		$runtime->join($branch);

		return null;
	}

	protected function loadData(Load $branch): void
	{
		if ($branch->step === 0) {
			$this->applySeparateQueryOptions($branch);
		}
		$this->executeSeparateByReferences($branch);
	}

	protected function observesTargetSlice(): bool
	{
		return true;
	}
}
