<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\Relation\LoadStrategy;
use ON\Data\Query\Relation\RelationLoadBranch;
use ON\Data\Query\Relation\RelationRef;

final class HasManyLoader extends AbstractLoader
{
	public const bool FOLLOWS_KEYS = true;

	private const DERIVED_ALIAS = '__ondata_limited_has_many';

	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relationRef = $branch->getRelationRef();

		if ($runtime->getLoadStrategy($branch) === LoadStrategy::JOIN) {
			if ($relationRef->hasPagination()) {
				throw RelationLoaderException::hasManyLimitOffsetJoinNotSupported($relationRef);
			}

			throw RelationLoaderException::joinedLoadingNotImplemented($relationRef);
		}

		$this->configureSeparateQuery($branch, $runtime, $this->loadData(...));
	}

	private function loadData(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();
		if ($relation->hasPagination() && $relation->getSorts() === []) {
			throw RelationLoaderException::hasManyLimitOffsetOrderRequired($relation);
		}

		$pairing = $relation->getRelationPath()->ownerKeyPairing();
		$this->executeSeparateByReferences(
			$branch,
			$runtime,
			$pairing,
			finalize: $this->prepareCollectionQuery($branch, $pairing, self::DERIVED_ALIAS),
			observeSliceCollection: $branch->getCollection(),
		);
	}

	public function join(RelationRef $relation): QuerySourceInterface
	{
		if ($relation->hasPagination()) {
			throw RelationLoaderException::hasManyLimitOffsetJoinNotSupported($relation);
		}

		return parent::join($relation);
	}
}
