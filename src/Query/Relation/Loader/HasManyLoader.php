<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use Closure;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\Load;
use ON\Data\Query\Relation\LoadStrategy;
use ON\Data\Query\Relation\RelationRef;

final class HasManyLoader extends AbstractLoader implements MatchesByKeyInterface
{
	public function fetch(Load $load): ?Closure
	{
		$relationRef = $load->getSelection();

		if ($this->resolveStrategy($load) === LoadStrategy::JOIN) {
			if ($relationRef->hasPagination()) {
				throw RelationLoaderException::hasManyLimitOffsetJoinNotSupported($relationRef);
			}

			throw RelationLoaderException::joinedLoadingNotImplemented($relationRef);
		}

		$load->observeSlices($this->resolveSliceCoverage($load));

		return $this->fetchMany($load, $this->newQuery($load));
	}

	public function join(RelationRef $relation): QuerySourceInterface
	{
		if ($relation->hasPagination()) {
			throw RelationLoaderException::hasManyLimitOffsetJoinNotSupported($relation);
		}

		return parent::join($relation);
	}
}
