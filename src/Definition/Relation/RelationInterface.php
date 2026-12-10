<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlannerInterface;
use ON\Data\Query\Relation\Loader\LoaderInterface;

interface RelationInterface
{
	public function getParent(): DefinitionInterface;

	public function getName(): string;

	public function collection(string $collectionName): self;

	public function getCollectionName(): string;

	public function getCollection(): CollectionInterface;

	public function nullable(bool $nullable): self;

	public function isNullable(): bool;

	public function cascade(bool $cascade): self;

	public function isCascade(): bool;

	public function foreignKey(bool $create = true): self;

	public function hasForeignKey(): bool;

	public function onDelete(ForeignKeyAction|string $action): self;

	public function getOnDelete(): ForeignKeyAction;

	public function getExplicitOnDelete(): ?ForeignKeyAction;

	public function onUpdate(ForeignKeyAction|string $action): self;

	public function getOnUpdate(): ForeignKeyAction;

	public function getExplicitOnUpdate(): ?ForeignKeyAction;

	/**
	 * @return list<ForeignKeySpec>
	 */
	public function getForeignKeySpecs(): array;

	/**
	 * Exclusive related rows exist only for this owner. Removing them from the
	 * relation deletes the target row instead of nulling / disconnecting.
	 */
	public function exclusive(bool $exclusive): self;

	public function isExclusive(): bool;

	public function load(string $load): self;

	public function getLoadStrategy(): string;

	public function innerKey(string|array $fieldName): self;

	public function getInnerKey(): string|array;

	public function getInnerKeys(): array;

	public function getInnerField(): FieldInterface;

	public function outerKey(string|array $fieldName): self;

	public function getOuterKey(): string|array;

	public function getOuterKeys(): array;

	public function getOuterField(): FieldInterface;

	public function getKeyPairing(): RelationKeyPairing;

	public function loader(string $loader): self;

	/**
	 * @return class-string<LoaderInterface>
	 */
	public function getLoader(): string;

	public function persistencePlanner(string $planner): self;

	/**
	 * @return class-string<RelationPersistencePlannerInterface>|null
	 */
	public function getPersistencePlanner(): ?string;

	public function where(array $where): self;

	public function getWhere(): array;

	public function orderBy(array $orderBy): self;

	public function getOrderBy(): array;

	/**
	 * Whether this relation resolves to one item or a collection.
	 */
	public function getCardinality(): RelationCardinality;

	/**
	 * Whether this is a junction/pivot relation (M2M) that uses a through table.
	 */
	public function isJunction(): bool;

	public function metadata(string $key, mixed $value = null): mixed;

	public function end(): DefinitionInterface;
}
