<?php

declare(strict_types=1);

namespace ON\Data\ORM\Sync;

use ON\Data\Query\Result\RelationBinding;
use ON\Data\Record\Record;
use ON\Data\Schema\FieldNode;

/** Synchronization evidence consumed after commit confirmation. */
interface SyncObservationInterface
{
	public function isExplicitUpdate(object $dto): bool;

	/** @return list<Record>|null */
	public function replacementOrder(Record $owner, string $relation): ?array;

	public function observedScalars(object $dto): bool;

	public function hasScalar(object $dto, string $path): bool;

	public function scalar(object $dto, string $path): mixed;

	/** @return array<string, mixed> */
	public function getScalars(object $dto): array;

	public function hasRelation(object $dto, string $relationPath): bool;

	public function relation(object $dto, string $relationPath): mixed;

	/** @return array<string, FieldNode> */
	public function extendedFields(object $dto): array;

	/** @return array<string, RelationBinding> */
	public function getRelationBindings(object $dto): array;

	/** @return list<CreatedDto> */
	public function createdDtos(): array;
}
