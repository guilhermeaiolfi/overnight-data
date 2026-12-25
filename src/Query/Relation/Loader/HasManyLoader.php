<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use Closure;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\Load;
use ON\Data\Query\Relation\LoadStrategy;
use ON\Data\Query\Relation\RelationRef;

final class HasManyLoader extends AbstractLoader
{
	public const bool FOLLOWS_KEYS = true;

	private const DERIVED_ALIAS = '__ondata_limited_has_many';

	public function fetch(Load $branch): ?Closure
	{
		$runtime = $branch->sql;
		$relationRef = $branch->selection;

		if ($runtime->strategy($branch) === LoadStrategy::JOIN) {
			if ($relationRef->hasPagination()) {
				throw RelationLoaderException::hasManyLimitOffsetJoinNotSupported($relationRef);
			}

			throw RelationLoaderException::joinedLoadingNotImplemented($relationRef);
		}

		return $this->configureSeparateQuery($branch, $this->loadData(...));
	}

	private function loadData(Load $branch): void
	{

		$relation = $branch->selection;
		if ($relation->hasPagination() && $relation->getSorts() === []) {
			throw RelationLoaderException::hasManyLimitOffsetOrderRequired($relation);
		}

		$pairing = $relation->getRelationPath()->ownerKeyPairing();
		$this->executeSeparateByReferences(
			$branch,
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
