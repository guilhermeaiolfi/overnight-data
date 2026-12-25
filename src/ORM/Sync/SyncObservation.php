<?php

declare(strict_types=1);

namespace ON\Data\ORM\Sync;

use ON\Data\Record\Record;

/** Evidências de sincronização consumidas após a confirmação. */
interface SyncObservation
{
	public function isExplicitUpdate(object $dto): bool;

	/** @return list<Record>|null */
	public function replacementOrder(Record $owner, string $relation): ?array;

	public function hasScalar(object $dto, string $path): bool;

	public function scalar(object $dto, string $path): mixed;

	public function hasRelation(object $dto, string $relationPath): bool;

	public function relation(object $dto, string $relationPath): mixed;

	/** @return list<DiscoveredRelation> */
	public function newRelations(): array;

	/** @return list<CreatedDto> */
	public function createdDtos(): array;
}
