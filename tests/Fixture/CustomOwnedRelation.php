<?php

declare(strict_types=1);

namespace Tests\ON\Data\Fixture;

use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\MetadataTrait;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Definition\Relation\ForeignKeySpec;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlannerInterface;
use ON\Data\Query\Relation\Loader\HasManyLoader;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Support\DefinitionNode;

final class CustomOwnedRelation extends DefinitionNode implements RelationInterface
{
	use MetadataTrait;

	public function getParent(): DefinitionInterface
	{
		$owner = $this->owner();

		return $owner instanceof DefinitionInterface
			? $owner
			: throw new LogicException("Relation '{$this->getName()}' parent is invalid.");
	}

	public function collection(string $collectionName): self
	{
		return $this->set('collectionName', $collectionName);
	}

	public function getCollectionName(): string
	{
		return $this->getString('collectionName');
	}

	public function getCollection(): CollectionInterface
	{
		$collection = $this->collectionLookup()->getCollection($this->getCollectionName());
		if ($collection === null) {
			throw new LogicException("Target collection {$this->getCollectionName()} is not registered.");
		}

		return $collection;
	}

	public function nullable(bool $nullable): self
	{
		return $this->set('nullable', $nullable);
	}

	public function isNullable(): bool
	{
		return $this->getBool('nullable');
	}

	public function cascade(bool $cascade): self
	{
		return $this->set('cascade', $cascade);
	}

	public function isCascade(): bool
	{
		return $this->getBool('cascade', true);
	}

	public function foreignKey(bool $create = true): self
	{
		return $this->set('foreign_key', $create);
	}

	public function hasForeignKey(): bool
	{
		return $this->getBool('foreign_key', true);
	}

	public function onDelete(ForeignKeyAction|string $action): self
	{
		$resolved = $action instanceof ForeignKeyAction ? $action : ForeignKeyAction::fromString($action);

		return $this->set('on_delete', $resolved->value);
	}

	public function getOnDelete(): ForeignKeyAction
	{
		return $this->getExplicitOnDelete() ?? ForeignKeyAction::NO_ACTION;
	}

	public function getExplicitOnDelete(): ?ForeignKeyAction
	{
		$value = $this->getNullableString('on_delete');

		return is_string($value) && $value !== '' ? ForeignKeyAction::fromString($value) : null;
	}

	public function onUpdate(ForeignKeyAction|string $action): self
	{
		$resolved = $action instanceof ForeignKeyAction ? $action : ForeignKeyAction::fromString($action);

		return $this->set('on_update', $resolved->value);
	}

	public function getOnUpdate(): ForeignKeyAction
	{
		return $this->getExplicitOnUpdate() ?? ForeignKeyAction::NO_ACTION;
	}

	public function getExplicitOnUpdate(): ?ForeignKeyAction
	{
		$value = $this->getNullableString('on_update');

		return is_string($value) && $value !== '' ? ForeignKeyAction::fromString($value) : null;
	}

	/**
	 * @return list<ForeignKeySpec>
	 */
	public function getForeignKeySpecs(): array
	{
		return [];
	}

	public function exclusive(bool $exclusive): self
	{
		return $this->set('exclusive', $exclusive);
	}

	public function isExclusive(): bool
	{
		return $this->getBool('exclusive');
	}

	public function load(string $load): self
	{
		return $this->set('load', $load);
	}

	public function getLoadStrategy(): string
	{
		return $this->getString('load', 'lazy');
	}

	/**
	 * @param string|list<string> $fieldName
	 */
	public function innerKey(string|array $fieldName): self
	{
		return $this->set('inner_keys', is_array($fieldName) ? array_values($fieldName) : [$fieldName]);
	}

	public function getInnerKey(): string|array
	{
		$keys = $this->getInnerKeys();

		return count($keys) === 1 ? $keys[0] : $keys;
	}

	/**
	 * @return list<string>
	 */
	public function getInnerKeys(): array
	{
		$keys = $this->getArray('inner_keys');
		$normalized = [];
		foreach ($keys as $key) {
			if (is_string($key) && $key !== '') {
				$normalized[] = $key;
			}
		}

		return $normalized;
	}

	public function getInnerField(): FieldInterface
	{
		return $this->getParent()->getField((string) $this->getInnerKey()) ?? throw new LogicException('Inner field is not defined.');
	}

	/**
	 * @param string|list<string> $fieldName
	 */
	public function outerKey(string|array $fieldName): self
	{
		return $this->set('outer_keys', is_array($fieldName) ? array_values($fieldName) : [$fieldName]);
	}

	public function getOuterKey(): string|array
	{
		$keys = $this->getOuterKeys();

		return count($keys) === 1 ? $keys[0] : $keys;
	}

	/**
	 * @return list<string>
	 */
	public function getOuterKeys(): array
	{
		$keys = $this->getArray('outer_keys');
		$normalized = [];
		foreach ($keys as $key) {
			if (is_string($key) && $key !== '') {
				$normalized[] = $key;
			}
		}

		return $normalized;
	}

	public function getOuterField(): FieldInterface
	{
		return $this->getCollection()->getField((string) $this->getOuterKey()) ?? throw new LogicException('Outer field is not defined.');
	}

	public function getKeyPairing(): RelationKeyPairing
	{
		return RelationKeyPairing::from($this->getInnerKeys(), $this->getOuterKeys());
	}

	public function loader(string $loader): self
	{
		$this->assertMutable();

		if (! is_a($loader, LoaderInterface::class, true)) {
			throw new LogicException(sprintf('Relation "%s" loader must implement %s.', $this->getName(), LoaderInterface::class));
		}

		return $this->set('loader', $loader);
	}

	public function getLoader(): string
	{
		$loader = $this->getString('loader', HasManyLoader::class);

		if ($loader === '' || ! is_a($loader, LoaderInterface::class, true)) {
			throw new LogicException(sprintf('Relation "%s" loader must implement %s.', $this->getName(), LoaderInterface::class));
		}

		return $loader;
	}

	public function persistencePlanner(string $planner): self
	{
		$this->assertMutable();

		if (! is_a($planner, RelationPersistencePlannerInterface::class, true)) {
			throw new LogicException(sprintf('Relation "%s" persistence planner must implement %s.', $this->getName(), RelationPersistencePlannerInterface::class));
		}

		return $this->set('persistencePlanner', $planner);
	}

	public function getPersistencePlanner(): ?string
	{
		$planner = $this->getNullableString('persistencePlanner');

		if ($planner === null) {
			return null;
		}

		if ($planner === '' || ! is_a($planner, RelationPersistencePlannerInterface::class, true)) {
			throw new LogicException(sprintf('Relation "%s" persistence planner must implement %s.', $this->getName(), RelationPersistencePlannerInterface::class));
		}

		return $planner;
	}

	/**
	 * @param array<array-key, mixed> $where
	 */
	public function where(array $where): self
	{
		return $this->set('where', $where);
	}

	public function getWhere(): array
	{
		return $this->getArray('where');
	}

	/**
	 * @param array<array-key, mixed> $orderBy
	 */
	public function orderBy(array $orderBy): self
	{
		return $this->set('orderBy', $orderBy);
	}

	public function getOrderBy(): array
	{
		return $this->getArray('orderBy');
	}

	public function getCardinality(): RelationCardinality
	{
		return RelationCardinality::MANY;
	}

	public function isJunction(): bool
	{
		return false;
	}

	public function options(): CustomRelationOptions
	{
		return $this->child(
			'options',
			CustomRelationOptions::class,
			CustomRelationOptions::class,
			'relation options',
		);
	}

	public function hasOptions(): bool
	{
		return $this->hasChild('options');
	}

	public function getOptions(): ?CustomRelationOptions
	{
		return $this->getChild(
			'options',
			CustomRelationOptions::class,
			'relation options',
		);
	}

	public function end(): DefinitionInterface
	{
		return $this->getParent();
	}
}
