<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;

/** @internal Root execution branch for one query fetch. */
final class RootLoadBranch extends LoadBranch
{
	public function __construct(
		private readonly SelectQuery $query,
		?RecordStore $store = null,
	) {
		$store?->assertUnlocked('Cannot publish reads while RecordStore is locked.');
		parent::__construct(store: $store);
	}

	public function seed(array $fields): Record
	{
		return $this->register(new Record($this->getCollection(), initialFields: $fields));
	}

	public function getLabel(): string
	{
		return $this->getCollection()->getName();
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
