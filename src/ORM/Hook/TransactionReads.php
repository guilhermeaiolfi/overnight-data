<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;

/** The command results and SQL connection of this transaction only. */
abstract class TransactionReads extends FlushScope
{
	public function getRecord(Key $key): ?Record
	{
		return $this->active()->getStore()?->find($key);
	}

	public function query(CollectionInterface $collection): SelectQuery
	{
		return $this->active()->query($collection, $this->active(...));
	}
}
