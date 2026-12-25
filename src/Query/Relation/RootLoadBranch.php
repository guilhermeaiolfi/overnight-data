<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\SelectQuery;

final class RootLoadBranch extends LoadBranch
{
	public function __construct(
		private readonly SelectQuery $query,
		?LoadRuntime $runtime = null,
	) {
		parent::__construct(new LoadStore($runtime));
		$this->setQueryContext($query, $query, null);
	}

	/** @internal Register a correlation-only owner without confirming it. */
	public function seed(array $fields): ResultRecord
	{
		return $this->register(new ResultRecord($fields));
	}

	public function getCollection(): CollectionInterface
	{
		return $this->query->getCollection();
	}

	public function getProjectionLevel(): SelectQuery
	{
		return $this->query;
	}
}
