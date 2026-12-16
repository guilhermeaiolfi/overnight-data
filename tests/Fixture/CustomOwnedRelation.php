<?php

declare(strict_types=1);

namespace Tests\ON\Data\Fixture;

use LogicException;
use ON\Data\Definition\Collection\AbstractCollection;
use ON\Data\Definition\Collection\CollectionDraft;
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

	private string $collectionName = '';

	private bool $nullable = false;

	private bool $cascade = true;

	private bool $foreignKey = true;

	private ?ForeignKeyAction $onDelete = null;

	private ?ForeignKeyAction $onUpdate = null;

	private bool $exclusive = false;

	private string $load = 'lazy';

	/** @var list<string> */
	private array $innerKeys = [];

	/** @var list<string> */
	private array $outerKeys = [];

	/** @var array<array-key, mixed> */
	private array $where = [];

	/** @var array<array-key, mixed> */
	private array $orderBy = [];

	private ?string $loader = HasManyLoader::class;

	private ?string $persistencePlanner = null;

	private ?CustomRelationOptions $options = null;

	/** @var array<string, mixed>|null */
	private ?array $pendingOptions = null;

	protected function exportState(): array
	{
		return [
			'collectionName' => $this->collectionName,
			'nullable' => $this->nullable,
			'cascade' => $this->cascade,
			'foreign_key' => $this->foreignKey,
			'on_delete' => $this->onDelete?->value,
			'on_update' => $this->onUpdate?->value,
			'exclusive' => $this->exclusive,
			'load' => $this->load,
			'inner_keys' => $this->innerKeys,
			'outer_keys' => $this->outerKeys,
			'where' => $this->where,
			'orderBy' => $this->orderBy,
			'loader' => $this->loader,
			'persistencePlanner' => $this->persistencePlanner,
			'metadata' => $this->exportMetadata(),
			'options' => $this->options !== null
				? $this->options->exportDefinition()
				: $this->pendingOptions,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (isset($state['collectionName']) && is_string($state['collectionName'])) {
			$this->collectionName = $state['collectionName'];
		}
		if (array_key_exists('nullable', $state)) {
			$this->nullable = (bool) $state['nullable'];
		}
		if (array_key_exists('cascade', $state)) {
			$this->cascade = (bool) $state['cascade'];
		}
		if (array_key_exists('foreign_key', $state)) {
			$this->foreignKey = $state['foreign_key'] === null ? true : (bool) $state['foreign_key'];
		}
		if (array_key_exists('on_delete', $state)) {
			$raw = $state['on_delete'];
			$this->onDelete = is_string($raw) && $raw !== '' ? ForeignKeyAction::fromString($raw) : null;
		}
		if (array_key_exists('on_update', $state)) {
			$raw = $state['on_update'];
			$this->onUpdate = is_string($raw) && $raw !== '' ? ForeignKeyAction::fromString($raw) : null;
		}
		if (array_key_exists('exclusive', $state)) {
			$this->exclusive = (bool) $state['exclusive'];
		}
		if (isset($state['load']) && is_string($state['load'])) {
			$this->load = $state['load'];
		}
		if (isset($state['inner_keys']) && is_array($state['inner_keys'])) {
			$this->innerKeys = array_values(array_map(static fn (mixed $key): string => (string) $key, $state['inner_keys']));
		}
		if (isset($state['outer_keys']) && is_array($state['outer_keys'])) {
			$this->outerKeys = array_values(array_map(static fn (mixed $key): string => (string) $key, $state['outer_keys']));
		}
		if (isset($state['where']) && is_array($state['where'])) {
			$this->where = self::sanitizePlainDataArray($state['where'], 'custom_relation.where');
		}
		if (isset($state['orderBy']) && is_array($state['orderBy'])) {
			$this->orderBy = self::sanitizePlainDataArray($state['orderBy'], 'custom_relation.orderBy');
		}
		if (array_key_exists('loader', $state)) {
			$this->loader = is_string($state['loader']) ? $state['loader'] : null;
		}
		if (array_key_exists('persistencePlanner', $state)) {
			$this->persistencePlanner = is_string($state['persistencePlanner']) ? $state['persistencePlanner'] : null;
		}

		$this->hydrateMetadata($state);

		$this->options = null;
		$this->pendingOptions = isset($state['options']) && is_array($state['options'])
			? $state['options']
			: null;
	}

	public function getParent(): DefinitionInterface
	{
		$owner = $this->owner();

		return $owner instanceof DefinitionInterface
			? $owner
			: throw new LogicException("Relation '{$this->getName()}' does not belong to a built runtime collection.");
	}

	public function collection(string $collectionName): self
	{
		$this->assertMutable('collection');
		$this->collectionName = $collectionName;

		return $this;
	}

	public function getCollectionName(): string
	{
		return $this->collectionName;
	}

	public function getCollection(): CollectionInterface
	{
		$collection = $this->getRegistry()->getCollection($this->collectionName);
		if ($collection === null) {
			throw new LogicException("Target collection {$this->collectionName} is not registered.");
		}

		return $collection;
	}

	public function nullable(bool $nullable): self
	{
		$this->assertMutable('nullable');
		$this->nullable = $nullable;

		return $this;
	}

	public function isNullable(): bool
	{
		return $this->nullable;
	}

	public function cascade(bool $cascade): self
	{
		$this->assertMutable('cascade');
		$this->cascade = $cascade;

		return $this;
	}

	public function isCascade(): bool
	{
		return $this->cascade;
	}

	public function foreignKey(bool $create = true): self
	{
		$this->assertMutable('foreignKey');
		$this->foreignKey = $create;

		return $this;
	}

	public function hasForeignKey(): bool
	{
		return $this->foreignKey;
	}

	public function onDelete(ForeignKeyAction|string $action): self
	{
		$this->assertMutable('onDelete');
		$this->onDelete = $action instanceof ForeignKeyAction ? $action : ForeignKeyAction::fromString($action);

		return $this;
	}

	public function getOnDelete(): ForeignKeyAction
	{
		return $this->onDelete ?? ForeignKeyAction::NO_ACTION;
	}

	public function getExplicitOnDelete(): ?ForeignKeyAction
	{
		return $this->onDelete;
	}

	public function onUpdate(ForeignKeyAction|string $action): self
	{
		$this->assertMutable('onUpdate');
		$this->onUpdate = $action instanceof ForeignKeyAction ? $action : ForeignKeyAction::fromString($action);

		return $this;
	}

	public function getOnUpdate(): ForeignKeyAction
	{
		return $this->onUpdate ?? ForeignKeyAction::NO_ACTION;
	}

	public function getExplicitOnUpdate(): ?ForeignKeyAction
	{
		return $this->onUpdate;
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
		$this->assertMutable('exclusive');
		$this->exclusive = $exclusive;

		return $this;
	}

	public function isExclusive(): bool
	{
		return $this->exclusive;
	}

	public function load(string $load): self
	{
		$this->assertMutable('load');
		$this->load = $load;

		return $this;
	}

	public function getLoadStrategy(): string
	{
		return $this->load;
	}

	public function innerKey(string|array $fieldName): self
	{
		$this->assertMutable('innerKey');
		$this->innerKeys = is_array($fieldName) ? array_values($fieldName) : [$fieldName];

		return $this;
	}

	public function getInnerKey(): string|array
	{
		return count($this->innerKeys) === 1 ? $this->innerKeys[0] : $this->innerKeys;
	}

	public function getInnerKeys(): array
	{
		return $this->innerKeys;
	}

	public function getInnerField(): FieldInterface
	{
		$owner = $this->owner();
		if (! $owner instanceof AbstractCollection) {
			throw new LogicException('Inner field is not defined.');
		}

		return $owner->getField((string) $this->getInnerKey()) ?? throw new LogicException('Inner field is not defined.');
	}

	public function outerKey(string|array $fieldName): self
	{
		$this->assertMutable('outerKey');
		$this->outerKeys = is_array($fieldName) ? array_values($fieldName) : [$fieldName];

		return $this;
	}

	public function getOuterKey(): string|array
	{
		return count($this->outerKeys) === 1 ? $this->outerKeys[0] : $this->outerKeys;
	}

	public function getOuterKeys(): array
	{
		return $this->outerKeys;
	}

	public function getOuterField(): FieldInterface
	{
		return $this->getCollection()->getField((string) $this->getOuterKey()) ?? throw new LogicException('Outer field is not defined.');
	}

	public function getKeyPairing(): RelationKeyPairing
	{
		return RelationKeyPairing::from($this->innerKeys, $this->outerKeys);
	}

	public function loader(string $loader): self
	{
		$this->assertMutable('loader');
		if (! is_a($loader, LoaderInterface::class, true)) {
			throw new LogicException(sprintf('Relation "%s" loader must implement %s.', $this->getName(), LoaderInterface::class));
		}

		$this->loader = $loader;

		return $this;
	}

	public function getLoader(): string
	{
		if ($this->loader === null || $this->loader === '') {
			throw new LogicException(sprintf('Relation "%s" does not define a loader.', $this->getName()));
		}

		if (! is_a($this->loader, LoaderInterface::class, true)) {
			throw new LogicException(sprintf('Relation "%s" loader must implement %s.', $this->getName(), LoaderInterface::class));
		}

		return $this->loader;
	}

	public function persistencePlanner(string $planner): self
	{
		$this->assertMutable('persistencePlanner');
		if (! is_a($planner, RelationPersistencePlannerInterface::class, true)) {
			throw new LogicException(sprintf('Relation "%s" persistence planner must implement %s.', $this->getName(), RelationPersistencePlannerInterface::class));
		}

		$this->persistencePlanner = $planner;

		return $this;
	}

	public function getPersistencePlanner(): ?string
	{
		if ($this->persistencePlanner === null) {
			return null;
		}

		if (! is_a($this->persistencePlanner, RelationPersistencePlannerInterface::class, true)) {
			throw new LogicException(sprintf('Relation "%s" persistence planner must implement %s.', $this->getName(), RelationPersistencePlannerInterface::class));
		}

		return $this->persistencePlanner;
	}

	public function where(array $where): self
	{
		$this->assertMutable('where');
		$this->where = self::sanitizePlainDataArray($where, 'custom_relation.where');

		return $this;
	}

	public function getWhere(): array
	{
		return $this->where;
	}

	public function orderBy(array $orderBy): self
	{
		$this->assertMutable('orderBy');
		$this->orderBy = self::sanitizePlainDataArray($orderBy, 'custom_relation.orderBy');

		return $this;
	}

	public function getOrderBy(): array
	{
		return $this->orderBy;
	}

	public function getCardinality(): RelationCardinality
	{
		return RelationCardinality::MANY;
	}

	public function isJunction(): bool
	{
		return false;
	}

	public function hasOptions(): bool
	{
		return $this->options !== null || $this->pendingOptions !== null;
	}

	public function getOptions(): ?CustomRelationOptions
	{
		if ($this->options !== null) {
			return $this->options;
		}

		if ($this->pendingOptions === null) {
			return null;
		}

		$this->options = $this->restoreChild(
			'options',
			$this->pendingOptions,
			CustomRelationOptions::class,
			'relation options',
		);
		$this->pendingOptions = null;

		return $this->options;
	}

	public function options(): CustomRelationOptions
	{
		$this->assertMutable('options');

		$existing = $this->getOptions();
		if ($existing !== null) {
			return $existing;
		}

		$this->options = $this->createChild(
			'options',
			CustomRelationOptions::class,
			CustomRelationOptions::class,
			'relation options',
		);

		return $this->options;
	}

	public function end(): CollectionDraft
	{
		$owner = $this->owner();

		return $owner instanceof CollectionDraft
			? $owner
			: throw new LogicException("Relation '{$this->getName()}' cannot navigate with end() outside authoring.");
	}
}
