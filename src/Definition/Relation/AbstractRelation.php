<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Exception\InvalidRelationParentException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\MetadataTrait;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlannerInterface;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Support\DefinitionNode;

abstract class AbstractRelation extends DefinitionNode implements RelationInterface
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
			throw new LogicException(sprintf("Relation '%s' parent is invalid.", $this->getName()));
		}

		return $owner;
	}

	public function collection(string $collectionName): self
	{
		$this->collectionName = $collectionName;

		return $this;
	}

	public function getCollectionName(): string
	{
		return $this->collectionName;
	}

	public function getCollection(): CollectionInterface
	{
		$collection = $this->getParent()->getRegistry()->getCollection($this->collectionName);
		if ($collection === null) {
			throw new LogicException("Target collection {$this->collectionName} is not registered.");
		}

		return $collection;
	}

	public function nullable(bool $nullable): self
	{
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
	public function exclusive(bool $exclusive): self
	{
		$this->exclusive = $exclusive;

		return $this;
	}

	public function isExclusive(): bool
	{
		return $this->exclusive;
	}

	public function where(array $where): self
	{
		$this->where = PlainData::sanitizeArray($where, sprintf('relation.%s.where', $this->getName()));

		return $this;
	}

	public function getWhere(): array
	{
		return $this->where;
	}

	public function orderBy(array $orderBy): self
	{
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
	public function cascade(bool $cascade): self
	{
		$this->cascade = $cascade;

		return $this;
	}

	public function isCascade(): bool
	{
		return $this->cascade;
	}

	public function foreignKey(bool $create = true): self
	{
		$this->foreignKey = $create;

		return $this;
	}

	public function hasForeignKey(): bool
	{
		return $this->foreignKey;
	}

	public function onDelete(ForeignKeyAction|string $action): self
	{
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
	public function load(string $load): self
	{
		$this->load = $load;

		return $this;
	}

	public function getLoadStrategy(): string
	{
		return $this->load;
	}

	public function innerKey(string|array $fieldName): self
	{
		$normalized = RelationKeyPairing::normalizeFields($fieldName, 'innerKey');
		$this->validateRelationKeys($normalized, $this->outerKeys);
		$this->innerKeys = $normalized;
		$this->resetKeyPairing();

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

		return $this->getParent()->getFields()->get($keys[0]);
	}

	public function outerKey(string|array $fieldName): self
	{
		$normalized = RelationKeyPairing::normalizeFields($fieldName, 'outerKey');
		$this->validateRelationKeys($this->innerKeys, $normalized);
		$this->outerKeys = $normalized;
		$this->resetKeyPairing();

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

	public function loader(string $loader): self
	{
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

	public function persistencePlanner(string $planner): self
	{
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

	public function end(): DefinitionInterface
	{
		return $this->getParent();
	}

	public function resetKeyPairing(): void
	{
		$this->keyPairing = null;
	}

	protected function requireCollectionParent(string $context): CollectionInterface
	{
		$parent = $this->getParent();
		if (! $parent instanceof CollectionInterface) {
			throw new InvalidRelationParentException(
				sprintf("%s requires a collection parent, '%s' given.", $context, $parent::class)
			);
		}

		return $parent;
	}

	/**
	 * @param list<string> $innerKeys
	 * @param list<string> $outerKeys
	 */
	protected function validateRelationKeys(array $innerKeys, array $outerKeys): void
	{
		if ($innerKeys !== [] && $outerKeys !== [] && count($innerKeys) !== count($outerKeys)) {
			throw new InvalidArgumentException(
				sprintf(
					"Relation '%s' key count mismatch: innerKeys has %d entries and outerKeys has %d.",
					$this->getName() ?: '(unnamed)',
					count($innerKeys),
					count($outerKeys)
				)
			);
		}

		if ($innerKeys !== [] && count($innerKeys) !== count(array_unique($innerKeys))) {
			throw new InvalidArgumentException("Relation '{$this->getName()}' contains duplicate inner keys.");
		}

		if ($outerKeys !== [] && count($outerKeys) !== count(array_unique($outerKeys))) {
			throw new InvalidArgumentException("Relation '{$this->getName()}' contains duplicate outer keys.");
		}

		$target = $this->getParent()->getRegistry()->getCollection($this->collectionName);
		if ($target !== null && $outerKeys !== []) {
			$targetPrimaryKeyCount = count($target->getPrimaryKey());
			if ($targetPrimaryKeyCount !== count($outerKeys)) {
				throw new InvalidArgumentException(
					sprintf(
						"Relation '%s' outerKeys count %d does not match target collection '%s' primary key count %d.",
						$this->getName() ?: '(unnamed)',
						count($outerKeys),
						$target->getName(),
						$targetPrimaryKeyCount
					)
				);
			}
		}
	}
}
