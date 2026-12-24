<?php

declare(strict_types=1);

namespace ON\Data\ORM\Sync;

/** Evidências de sincronização consumidas após a confirmação. */
interface SyncObservation
{
	public function isExplicitUpdate(object $dto): bool;

	public function hasScalar(object $dto, string $path): bool;

	public function scalar(object $dto, string $path): mixed;

	public function hasRelation(object $dto, string $relationPath): bool;

	public function relation(object $dto, string $relationPath): mixed;

	/** @return list<DiscoveredRelation> */
	public function newRelations(): array;

	/** @return list<CreatedDto> */
	public function createdDtos(): array;
}
