<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Plugin\DefinitionPlugin;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlannerInterface;
use ON\Data\Query\Relation\Loader\LoaderInterface;

/**
 * Read-only relation definition contract.
 */
interface RelationInterface
{
	public function getParent(): DefinitionInterface;

	public function getName(): string;

	public function getCollectionName(): string;

	public function getCollection(): CollectionInterface;

	public function isNullable(): bool;

	public function isCascade(): bool;

	public function hasForeignKey(): bool;

	public function getOnDelete(): ForeignKeyAction;

	public function getExplicitOnDelete(): ?ForeignKeyAction;

	public function getOnUpdate(): ForeignKeyAction;

	public function getExplicitOnUpdate(): ?ForeignKeyAction;

	/**
	 * @return list<ForeignKeySpec>
	 */
	public function getForeignKeySpecs(): array;

	public function isExclusive(): bool;

	public function getLoadStrategy(): string;

	/**
	 * @return string|list<string>
	 */
	public function getInnerKey(): string|array;

	/**
	 * @return list<string>
	 */
	public function getInnerKeys(): array;

	public function getInnerField(): FieldInterface;

	/**
	 * @return string|list<string>
	 */
	public function getOuterKey(): string|array;

	/**
	 * @return list<string>
	 */
	public function getOuterKeys(): array;

	public function getOuterField(): FieldInterface;

	public function getKeyPairing(): RelationKeyPairing;

	/**
	 * @return class-string<LoaderInterface>
	 */
	public function getLoader(): string;

	/**
	 * @return class-string<RelationPersistencePlannerInterface>|null
	 */
	public function getPersistencePlanner(): ?string;

	/**
	 * @return array<array-key, mixed>
	 */
	public function getWhere(): array;

	/**
	 * @return array<array-key, mixed>
	 */
	public function getOrderBy(): array;

	/**
	 * Whether this relation resolves to one item or a collection.
	 */
	public function getCardinality(): RelationCardinality;

	/**
	 * Whether this is a junction/pivot relation (M2M) that uses a through table.
	 */
	public function isJunction(): bool;

	public function getMetadata(string $key, mixed $default = null): mixed;

	public function hasMetadata(string $key): bool;

	public function hasPlugin(string $class): bool;

	/**
	 * @template T of DefinitionPlugin
	 * @param class-string<T> $class
	 * @return T|null
	 */
	public function getPlugin(string $class): ?DefinitionPlugin;
}
