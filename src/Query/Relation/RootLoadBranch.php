<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;

final class RootLoadBranch extends LoadBranch
{
	public function __construct(
		private readonly SelectQuery $query,
		?RecordStore $store = null,
	) {
		$store?->assertUnlocked('Cannot publish reads while RecordStore is locked.');
		parent::__construct(store: $store);
	}

	/** @internal Register a correlation-only owner without confirming it. */
	public function seed(array $fields): Record
	{
		return $this->register(new Record($this->getCollection(), initialFields: $fields));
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
