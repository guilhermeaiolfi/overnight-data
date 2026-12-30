<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use Closure;
use ON\Data\Query\Relation\Load;
use ON\Data\Query\Relation\LoadStrategy;

abstract class AbstractSingularLoader extends AbstractLoader
{
	public function fetch(Load $load): ?Closure
	{
		if ($load->hasSource()) {
			return null;
		}
		if ($this->observesTargetSlice()) {
			$load->observeSlices($this->resolveSliceCoverage($load));
		}
		$options = $load->getSelectionOptions();
		$default = $options !== null && $options->getConditions() !== [] ? LoadStrategy::SEPARATE_QUERY : LoadStrategy::JOIN;
		if ($this->resolveStrategy($load, $default) === LoadStrategy::SEPARATE_QUERY) {
			$this->configureSeparateQuery($load, $this->query($load->getSelection()));

			return $this->loadData(...);
		}

		if ($options !== null) {
			$this->assertNoJoinedSelectionOptions($load);
		}
		$load->bindSource($load->getQueryRelation());

		return null;
	}

	protected function loadData(Load $branch): void
	{
		if ($branch->getSelectionOptions() !== null) {
			$this->applySeparateQueryOptions($branch);
		}
		$this->executeSeparateByReferences($branch);
	}

	protected function observesTargetSlice(): bool
	{
		return true;
	}
}
