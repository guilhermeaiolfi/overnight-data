<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use Closure;
use ON\Data\Query\Relation\Load;
use ON\Data\Query\Relation\LoadStrategy;

abstract class AbstractSingularLoader extends AbstractLoader implements MatchesByKey
{
	public function fetch(Load $load): ?Closure
	{
		if ($load->sql->isMapped($load)) {
			return null;
		}
		if ($this->observesTargetSlice()) {
			$load->observeSlices($this->resolveSliceCoverage($load));
		}
		$sql = $load->sql;
		$options = $load->selectionOptions();
		$default = $options !== null && $options->getConditions() !== [] ? LoadStrategy::SEPARATE_QUERY : LoadStrategy::JOIN;
		if ($sql->strategy($load, $default) === LoadStrategy::SEPARATE_QUERY) {
			return $this->configureSeparateQuery($load, $this->loadData(...));
		}

		if ($options !== null) {
			$this->assertNoJoinedSelectionOptions($load);
		}
		$sql->join($load);

		return null;
	}

	protected function loadData(Load $branch): void
	{
		if ($branch->selectionOptions() !== null) {
			$this->applySeparateQueryOptions($branch);
		}
		$this->executeSeparateByReferences($branch);
	}

	protected function observesTargetSlice(): bool
	{
		return true;
	}
}
