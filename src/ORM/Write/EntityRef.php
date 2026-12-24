<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Record\Record;

/**
 * Referência opaca a uma identidade na Session (devolvida por $session->identify()).
 * Não expõe Record nem ChangeSet na API pública.
 */
final readonly class EntityRef
{
	public function __construct(
		private Record $record,
		private Session $session,
	) {
	}

	public function collectionName(): string
	{
		return $this->record->collection->getName();
	}

	public function collection(): CollectionInterface
	{
		return $this->record->collection;
	}

	public function hasKey(): bool
	{
		return $this->record->hasKey();
	}

	public function key(): Key
	{
		return $this->record->key();
	}

	/** @internal */
	public function internalRecord(): Record
	{
		return $this->record;
	}

	/** @internal */
	public function ownerSession(): Session
	{
		return $this->session;
	}
}
