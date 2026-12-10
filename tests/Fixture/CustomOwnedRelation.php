<?php

declare(strict_types=1);

namespace Tests\ON\Data\Fixture;

use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Internal\DefinitionFactory;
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

	private ?CustomRelationOptions $options = null;

	protected static function definitionDefaults(): array
	{
		return [
			'class' => static::class,
			'collectionName' => '',
			'nullable' => false,
			'cascade' => true,
			'foreign_key' => true,
			'on_delete' => null,
			'on_update' => null,
			'exclusive' => false,
			'load' => 'lazy',
			'inner_keys' => [],
			'outer_keys' => [],
			'where' => [],
			'orderBy' => [],
			'loader' => HasManyLoader::class,
			'persistencePlanner' => null,
			'metadata' => [],
			'options' => null,
		];
	}

	public function getParent(): DefinitionInterface
	{
		$owner = $this->owner();

		return $owner instanceof DefinitionInterface
			? $owner
			: throw new LogicException("Relation '{$this->getName()}' parent is invalid.");
	}

	public function collection(string $collectionName): self
	{
		$this->set('collectionName', $collectionName);

		return $this;
	}

	public function getCollectionName(): string
	{
		return (string) $this->get('collectionName');
	}

	public function getCollection(): CollectionInterface
	{
		$collection = $this->getParent()->getRegistry()->getCollection($this->getCollectionName());
		if ($collection === null) {
			throw new LogicException("Target collection {$this->getCollectionName()} is not registered.");
		}

		return $collection;
	}

	public function nullable(bool $nullable): self
	{
		$this->set('nullable', $nullable);

		return $this;
	}

	public function isNullable(): bool
	{
		return (bool) $this->get('nullable');
	}

	public function cascade(bool $cascade): self
	{
		$this->set('cascade', $cascade);

		return $this;
	}

	public function isCascade(): bool
	{
		return (bool) $this->get('cascade');
	}

	public function foreignKey(bool $create = true): self
	{
		$this->set('foreign_key', $create);

		return $this;
	}

	public function hasForeignKey(): bool
	{
		$value = $this->get('foreign_key');

		return $value === null ? true : (bool) $value;
	}

	public function onDelete(ForeignKeyAction|string $action): self
	{
		$resolved = $action instanceof ForeignKeyAction ? $action : ForeignKeyAction::fromString($action);
		$this->set('on_delete', $resolved->value);

		return $this;
	}

	public function getOnDelete(): ForeignKeyAction
	{
		return $this->getExplicitOnDelete() ?? ForeignKeyAction::NO_ACTION;
	}

	public function getExplicitOnDelete(): ?ForeignKeyAction
	{
		$value = $this->get('on_delete');

		return is_string($value) && $value !== '' ? ForeignKeyAction::fromString($value) : null;
	}

	public function onUpdate(ForeignKeyAction|string $action): self
	{
		$resolved = $action instanceof ForeignKeyAction ? $action : ForeignKeyAction::fromString($action);
		$this->set('on_update', $resolved->value);

		return $this;
	}

	public function getOnUpdate(): ForeignKeyAction
	{
		return $this->getExplicitOnUpdate() ?? ForeignKeyAction::NO_ACTION;
	}

	public function getExplicitOnUpdate(): ?ForeignKeyAction
	{
		$value = $this->get('on_update');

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
		$this->set('exclusive', $exclusive);

		return $this;
	}

	public function isExclusive(): bool
	{
		return (bool) $this->get('exclusive');
	}

	public function load(string $load): self
	{
		$this->set('load', $load);

		return $this;
	}

	public function getLoadStrategy(): string
	{
		return (string) $this->get('load');
	}

	public function innerKey(string|array $fieldName): self
	{
		$this->set('inner_keys', is_array($fieldName) ? array_values($fieldName) : [$fieldName]);

		return $this;
	}

	public function getInnerKey(): string|array
	{
		$keys = $this->getInnerKeys();

		return count($keys) === 1 ? $keys[0] : $keys;
	}

	public function getInnerKeys(): array
	{
		$keys = $this->get('inner_keys');

		return is_array($keys) ? $keys : [];
	}

	public function getInnerField(): FieldInterface
	{
		return $this->getParent()->getField((string) $this->getInnerKey()) ?? throw new LogicException('Inner field is not defined.');
	}

	public function outerKey(string|array $fieldName): self
	{
		$this->set('outer_keys', is_array($fieldName) ? array_values($fieldName) : [$fieldName]);

		return $this;
	}

	public function getOuterKey(): string|array
	{
		$keys = $this->getOuterKeys();

		return count($keys) === 1 ? $keys[0] : $keys;
	}

	public function getOuterKeys(): array
	{
		$keys = $this->get('outer_keys');

		return is_array($keys) ? $keys : [];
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
		if (! is_a($loader, LoaderInterface::class, true)) {
			throw new LogicException(sprintf('Relation "%s" loader must implement %s.', $this->getName(), LoaderInterface::class));
		}

		$this->set('loader', $loader);

		return $this;
	}

	public function getLoader(): string
	{
		$loader = $this->get('loader');

		if (! is_string($loader) || $loader === '') {
			throw new LogicException(sprintf('Relation "%s" does not define a loader.', $this->getName()));
		}

		if (! is_a($loader, LoaderInterface::class, true)) {
			throw new LogicException(sprintf('Relation "%s" loader must implement %s.', $this->getName(), LoaderInterface::class));
		}

		return $loader;
	}

	public function persistencePlanner(string $planner): self
	{
		if (! is_a($planner, RelationPersistencePlannerInterface::class, true)) {
			throw new LogicException(sprintf('Relation "%s" persistence planner must implement %s.', $this->getName(), RelationPersistencePlannerInterface::class));
		}

		$this->set('persistencePlanner', $planner);

		return $this;
	}

	public function getPersistencePlanner(): ?string
	{
		$planner = $this->get('persistencePlanner');

		if ($planner === null) {
			return null;
		}

		if (! is_string($planner) || ! is_a($planner, RelationPersistencePlannerInterface::class, true)) {
			throw new LogicException(sprintf('Relation "%s" persistence planner must implement %s.', $this->getName(), RelationPersistencePlannerInterface::class));
		}

		return $planner;
	}

	public function where(array $where): self
	{
		$this->set('where', $where);

		return $this;
	}

	public function getWhere(): array
	{
		$where = $this->get('where');

		return is_array($where) ? $where : [];
	}

	public function orderBy(array $orderBy): self
	{
		$this->set('orderBy', $orderBy);

		return $this;
	}

	public function getOrderBy(): array
	{
		$orderBy = $this->get('orderBy');

		return is_array($orderBy) ? $orderBy : [];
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
		if ($this->options !== null) {
			return $this->options;
		}

		if (! isset($this->items['options']) || ! is_array($this->items['options'])) {
			$this->items['options'] = [];
			$optionItems = &$this->items['options'];
			$this->options = DefinitionFactory::create(
				$this,
				'options',
				$optionItems,
				CustomRelationOptions::class,
				CustomRelationOptions::class,
				'relation options',
			);

			return $this->options;
		}

		$optionItems = &$this->items['options'];

		/** @var CustomRelationOptions $options */
		$options = DefinitionFactory::restore(
			$this,
			'options',
			$optionItems,
			CustomRelationOptions::class,
			'relation options',
		);

		return $this->options = $options;
	}

	public function end(): DefinitionInterface
	{
		return $this->getParent();
	}

	protected function initializeRuntimeState(): void
	{
		parent::initializeRuntimeState();
		$this->metadataMap = null;
		$this->options = null;

		if (isset($this->items['options']) && is_array($this->items['options'])) {
			$this->options();
		}
	}
}
