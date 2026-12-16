<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Collection\AbstractCollection;
use ON\Data\Definition\Collection\CollectionDraft;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Exception\InvalidRelationParentException;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\MetadataTrait;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlannerInterface;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Support\DefinitionNode;

abstract class AbstractRelation extends DefinitionNode implements RelationInterface, BuildableRelationInterface
{
	use MetadataTrait;

	protected bool $nullable = false;

	protected bool $cascade = true;

	protected bool $foreignKey = true;

	protected ?ForeignKeyAction $onDelete = null;

	protected ?ForeignKeyAction $onUpdate = null;

	protected bool $exclusive = false;

	protected string $load = 'lazy';

	/** @var list<string> */
	protected array $innerKeys = [];

	/** @var list<string> */
	protected array $outerKeys = [];

	protected string $collectionName = '';

	/** @var array<array-key, mixed> */
	protected array $where = [];

	/** @var array<array-key, mixed> */
	protected array $orderBy = [];

	protected ?string $loader = null;

	protected ?string $persistencePlanner = null;

	protected ?RelationKeyPairing $keyPairing = null;

	public function prepareForBuild(DefinitionBuildContext $context): void
	{
	}

	public function validateForBuild(DefinitionBuildContext $context): void
	{
		$parent = $this->requireAuthoringParent(static::class);

		$target = null;
		if ($this->collectionName !== '') {
			$target = $context->getCollection($this->collectionName);
			if ($target === null) {
				throw new RelationException(sprintf(
					"Relation '%s.%s' references unknown target collection '%s'.",
					$parent->getName(),
					$this->getName(),
					$this->collectionName,
				));
			}
		}

		if ($this->innerKeys !== [] && $this->outerKeys !== [] && count($this->innerKeys) !== count($this->outerKeys)) {
			throw new InvalidArgumentException(sprintf(
				"Relation '%s.%s' key count mismatch: innerKeys has %d entries and outerKeys has %d.",
				$parent->getName(),
				$this->getName(),
				count($this->innerKeys),
				count($this->outerKeys),
			));
		}

		foreach ($this->innerKeys as $innerKey) {
			if (! $parent->hasField($innerKey)) {
				throw new RelationException(sprintf(
					"Relation '%s.%s' references missing inner field '%s.%s'.",
					$parent->getName(),
					$this->getName(),
					$parent->getName(),
					$innerKey,
				));
			}
		}

		if ($target !== null) {
			foreach ($this->outerKeys as $outerKey) {
				if (! $target->hasField($outerKey)) {
					throw new RelationException(sprintf(
						"Relation '%s.%s' references missing outer field '%s.%s'.",
						$parent->getName(),
						$this->getName(),
						$target->getName(),
						$outerKey,
					));
				}
			}
		}
	}

	protected function exportState(): array
	{
		return [
			'nullable' => $this->nullable,
			'cascade' => $this->cascade,
			'foreign_key' => $this->foreignKey,
			'on_delete' => $this->onDelete?->value,
			'on_update' => $this->onUpdate?->value,
			'exclusive' => $this->exclusive,
			'load' => $this->load,
			'inner_keys' => $this->innerKeys,
			'outer_keys' => $this->outerKeys,
			'collectionName' => $this->collectionName,
			'where' => $this->where,
			'orderBy' => $this->orderBy,
			'loader' => $this->loader,
			'persistencePlanner' => $this->persistencePlanner,
			'metadata' => $this->exportMetadata(),
		];
	}

	protected function hydrateState(array $state): void
	{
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
			$rawOnDelete = $state['on_delete'];
			$this->onDelete = is_string($rawOnDelete) && $rawOnDelete !== ''
				? ForeignKeyAction::fromString($rawOnDelete)
				: null;
		}
		if (array_key_exists('on_update', $state)) {
			$rawOnUpdate = $state['on_update'];
			$this->onUpdate = is_string($rawOnUpdate) && $rawOnUpdate !== ''
				? ForeignKeyAction::fromString($rawOnUpdate)
				: null;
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
		if (isset($state['collectionName']) && is_string($state['collectionName'])) {
			$this->collectionName = $state['collectionName'];
		}
		if (isset($state['where']) && is_array($state['where'])) {
			$this->where = PlainData::sanitizeArray($state['where'], sprintf('relation.%s.where', $this->getName()));
		}
		if (isset($state['orderBy']) && is_array($state['orderBy'])) {
			$this->orderBy = PlainData::sanitizeArray($state['orderBy'], sprintf('relation.%s.orderBy', $this->getName()));
		}
		if (array_key_exists('loader', $state)) {
			$this->loader = is_string($state['loader']) ? $state['loader'] : null;
		}
		if (array_key_exists('persistencePlanner', $state)) {
			$this->persistencePlanner = is_string($state['persistencePlanner']) ? $state['persistencePlanner'] : null;
		}

		$this->hydrateMetadata($state);
		$this->keyPairing = null;
	}

	public function getParent(): DefinitionInterface
	{
		$owner = $this->owner();

		if (! $owner instanceof DefinitionInterface) {
			throw new LogicException(sprintf("Relation '%s' does not belong to a built runtime collection.", $this->getName()));
		}

		return $owner;
	}

	public function collection(string $collectionName): static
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

	public function nullable(bool $nullable): static
	{
		$this->assertMutable('nullable');
		$this->nullable = $nullable;

		return $this;
	}

	public function isNullable(): bool
	{
		return $this->nullable;
	}

	/**
	 * Exclusive related rows exist only for this owner. Removing them from the
	 * relation deletes the target row instead of nulling outer keys.
	 */
	public function exclusive(bool $exclusive): static
	{
		$this->assertMutable('exclusive');
		$this->exclusive = $exclusive;

		return $this;
	}

	public function isExclusive(): bool
	{
		return $this->exclusive;
	}

	/**
	 * @param array<array-key, mixed> $where
	 */
	public function where(array $where): static
	{
		$this->assertMutable('where');
		$this->where = PlainData::sanitizeArray($where, sprintf('relation.%s.where', $this->getName()));

		return $this;
	}

	public function getWhere(): array
	{
		return $this->where;
	}

	/**
	 * @param array<array-key, mixed> $orderBy
	 */
	public function orderBy(array $orderBy): static
	{
		$this->assertMutable('orderBy');
		$this->orderBy = PlainData::sanitizeArray($orderBy, sprintf('relation.%s.orderBy', $this->getName()));

		return $this;
	}

	public function getOrderBy(): array
	{
		return $this->orderBy;
	}

	/**
	 * Stored for external schema tools (for example Cycle ORM bridges).
	 * ON\Data Session persistence does not interpret cascade.
	 */
	public function cascade(bool $cascade): static
	{
		$this->assertMutable('cascade');
		$this->cascade = $cascade;

		return $this;
	}

	public function isCascade(): bool
	{
		return $this->cascade;
	}

	public function foreignKey(bool $create = true): static
	{
		$this->assertMutable('foreignKey');
		$this->foreignKey = $create;

		return $this;
	}

	public function hasForeignKey(): bool
	{
		return $this->foreignKey;
	}

	public function onDelete(ForeignKeyAction|string $action): static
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

	public function onUpdate(ForeignKeyAction|string $action): static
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

	/**
	 * Stored for external schema tools (for example Cycle ORM bridges).
	 * ON\Data does not implement lazy loading; query relation loading is explicit.
	 */
	public function load(string $load): static
	{
		$this->assertMutable('load');
		$this->load = $load;

		return $this;
	}

	public function getLoadStrategy(): string
	{
		return $this->load;
	}

	/**
	 * @param string|list<string> $fieldName
	 */
	public function innerKey(string|array $fieldName): static
	{
		$this->assertMutable('innerKey');
		$normalized = RelationKeyPairing::normalizeFields($fieldName, 'innerKey');
		if (count($normalized) !== count(array_unique($normalized))) {
			throw new InvalidArgumentException("Relation '{$this->getName()}' contains duplicate inner keys.");
		}
		$this->innerKeys = $normalized;
		$this->keyPairing = null;

		return $this;
	}

	public function getInnerKey(): string|array
	{
		$keys = $this->getInnerKeys();
		if (count($keys) !== 1) {
			throw new LogicException('getInnerKey() is only available for single-key relations. Use getInnerKeys() instead.');
		}

		return $keys[0];
	}

	public function getInnerKeys(): array
	{
		if ($this->innerKeys === []) {
			throw new LogicException("Inner key is not defined for relation {$this->getName()}.");
		}

		return $this->innerKeys;
	}

	public function getInnerField(): FieldInterface
	{
		$keys = $this->getInnerKeys();
		if (count($keys) !== 1) {
			throw new LogicException('getInnerField() is only available for single-key relations. Use getInnerKeys() instead.');
		}

		return $this->requireCollectionOwner(static::class)->getFields()->get($keys[0]);
	}

	/**
	 * @param string|list<string> $fieldName
	 */
	public function outerKey(string|array $fieldName): static
	{
		$this->assertMutable('outerKey');
		$normalized = RelationKeyPairing::normalizeFields($fieldName, 'outerKey');
		if (count($normalized) !== count(array_unique($normalized))) {
			throw new InvalidArgumentException("Relation '{$this->getName()}' contains duplicate outer keys.");
		}
		$this->outerKeys = $normalized;
		$this->keyPairing = null;

		return $this;
	}

	public function getOuterKey(): string|array
	{
		$keys = $this->getOuterKeys();
		if (count($keys) !== 1) {
			throw new LogicException('getOuterKey() is only available for single-key relations. Use getOuterKeys() instead.');
		}

		return $keys[0];
	}

	public function getOuterKeys(): array
	{
		if ($this->outerKeys === []) {
			throw new LogicException("Outer key is not defined for relation {$this->getName()}.");
		}

		return $this->outerKeys;
	}

	public function getOuterField(): FieldInterface
	{
		$keys = $this->getOuterKeys();
		if (count($keys) !== 1) {
			throw new LogicException('getOuterField() is only available for single-key relations. Use getOuterKeys() instead.');
		}

		return $this->getCollection()->getFields()->get($keys[0]);
	}

	public function getKeyPairing(): RelationKeyPairing
	{
		return $this->keyPairing ??= RelationKeyPairing::from(
			$this->getInnerKeys(),
			$this->getOuterKeys(),
		);
	}

	public function loader(string $loader): static
	{
		$this->assertMutable('loader');

		if (! is_a($loader, LoaderInterface::class, true)) {
			throw new InvalidArgumentException(sprintf(
				'Relation "%s" loader must implement %s.',
				$this->getName(),
				LoaderInterface::class,
			));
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
			throw new InvalidArgumentException(sprintf(
				'Relation "%s" loader must implement %s.',
				$this->getName(),
				LoaderInterface::class,
			));
		}

		return $this->loader;
	}

	public function persistencePlanner(string $planner): static
	{
		$this->assertMutable('persistencePlanner');

		if (! is_a($planner, RelationPersistencePlannerInterface::class, true)) {
			throw new InvalidArgumentException(sprintf(
				'Relation "%s" persistence planner must implement %s.',
				$this->getName(),
				RelationPersistencePlannerInterface::class,
			));
		}

		$this->persistencePlanner = $planner;

		return $this;
	}

	public function getPersistencePlanner(): ?string
	{
		if ($this->persistencePlanner === null) {
			return null;
		}

		if ($this->persistencePlanner === '' || ! is_a($this->persistencePlanner, RelationPersistencePlannerInterface::class, true)) {
			throw new InvalidArgumentException(sprintf(
				'Relation "%s" persistence planner must implement %s.',
				$this->getName(),
				RelationPersistencePlannerInterface::class,
			));
		}

		return $this->persistencePlanner;
	}

	public function getCardinality(): RelationCardinality
	{
		return RelationCardinality::SINGLE;
	}

	public function isJunction(): bool
	{
		return false;
	}

	public function end(): CollectionDraft
	{
		$owner = $this->owner();

		if (! $owner instanceof CollectionDraft) {
			throw new LogicException(sprintf("Relation '%s' cannot navigate with end() outside authoring.", $this->getName()));
		}

		return $owner;
	}

	public function resetKeyPairing(): void
	{
		$this->assertMutable('resetKeyPairing');
		$this->keyPairing = null;
	}

	protected function requireCollectionOwner(string $context): AbstractCollection
	{
		$owner = $this->owner();
		if (! $owner instanceof AbstractCollection) {
			throw new InvalidRelationParentException(
				sprintf("%s requires a collection parent, '%s' given.", $context, $owner::class)
			);
		}

		return $owner;
	}

	protected function requireAuthoringParent(string $context): CollectionDraft
	{
		$owner = $this->owner();
		if (! $owner instanceof CollectionDraft) {
			throw new InvalidRelationParentException(
				sprintf("%s build requires a collection draft parent, '%s' given.", $context, $owner::class)
			);
		}

		return $owner;
	}

	protected function validateRequiredTargetAndKeys(DefinitionBuildContext $context): CollectionDraft
	{
		$parent = $this->requireAuthoringParent(static::class);

		if ($this->collectionName === '') {
			throw new RelationException(sprintf(
				"Relation '%s.%s' must define a target collection.",
				$parent->getName(),
				$this->getName(),
			));
		}

		$target = $context->getCollection($this->collectionName);
		if ($target === null) {
			throw new RelationException(sprintf(
				"Relation '%s.%s' references unknown target collection '%s'.",
				$parent->getName(),
				$this->getName(),
				$this->collectionName,
			));
		}

		if ($this->innerKeys === []) {
			throw new RelationException(sprintf(
				"Relation '%s.%s' must define innerKey().",
				$parent->getName(),
				$this->getName(),
			));
		}

		if ($this->outerKeys === []) {
			throw new RelationException(sprintf(
				"Relation '%s.%s' must define outerKey().",
				$parent->getName(),
				$this->getName(),
			));
		}

		return $target;
	}
}
