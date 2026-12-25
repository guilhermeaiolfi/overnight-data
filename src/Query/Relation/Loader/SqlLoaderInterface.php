<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;

/** SQL operations on a relation used outside its selected branch. */
interface SqlLoaderInterface extends LoaderInterface
{
	public function join(RelationRef $relation): QuerySourceInterface;

	public function correlate(RelationRef $relation): SelectQuery;
}
