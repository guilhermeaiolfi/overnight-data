<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Record\Record;

/**
 * Opaque reference to an identity in the Session (returned by $session->identify()).
 * Does not expose Record or ChangeSet in the public API.
 */
final readonly class EntityRef
{
	public function __construct(
		private Record $record,
		private Session $session,
	) {
	}

	public function getCollectionName(): string
	{
		return $this->record->collection->getName();
	}

	public function getCollection(): CollectionInterface
	{
		return $this->record->collection;
	}

	public function hasKey(): bool
	{
		return $this->record->hasKey();
	}

	public function getKey(): Key
	{
		return $this->record->getKey();
	}

	/** @internal */
	public function getInternalRecord(): Record
	{
		return $this->session->recordStore->getCurrent($this->record);
	}

	/** @internal */
	public function getOwnerSession(): Session
	{
		return $this->session;
	}
}
