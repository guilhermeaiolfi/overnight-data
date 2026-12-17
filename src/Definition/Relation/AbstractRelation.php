<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Exception\InvalidRelationParentException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\MetadataTrait;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlannerInterface;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Support\DefinitionNode;

/**
 * Structurally read-only runtime base for relation definitions.
 *
 * Mutable authoring relations extend their concrete relation class and use {@see MutableRelationTrait}.
 */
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
		if (isset($state['loader']) && is_string($state['loader']) && $state['loader'] !== '') {
			$this->loader = $state['loader'];
		}
		if (isset($state['persistencePlanner']) && is_string($state['persistencePlanner']) && $state['persistencePlanner'] !== '') {
			$this->persistencePlanner = $state['persistencePlanner'];
		}

		$this->hydrateMetadata($state);
		$this->keyPairing = null;
	}

	public function getParent(): DefinitionInterface
	{
		$owner = $this->owner();

		if (! $owner instanceof DefinitionInterface) {
			throw new LogicException(sprintf("Relation '%s' does not belong to a collection.", $this->getName()));
		}

		return $owner;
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

	public function isNullable(): bool
	{
		return $this->nullable;
	}

	public function isExclusive(): bool
	{
		return $this->exclusive;
	}

	public function getWhere(): array
	{
		return $this->where;
	}

	public function getOrderBy(): array
	{
		return $this->orderBy;
	}

	public function isCascade(): bool
	{
		return $this->cascade;
	}

	public function hasForeignKey(): bool
	{
		return $this->foreignKey;
	}

	public function getOnDelete(): ForeignKeyAction
	{
		return $this->onDelete ?? ForeignKeyAction::NO_ACTION;
	}

	public function getExplicitOnDelete(): ?ForeignKeyAction
	{
		return $this->onDelete;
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

	public function getLoadStrategy(): string
	{
		return $this->load;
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

	protected function requireCollectionOwner(string $context): Collection
	{
		$owner = $this->owner();
		if (! $owner instanceof Collection) {
			throw new InvalidRelationParentException(
				sprintf("%s requires a collection parent, '%s' given.", $context, $owner::class)
			);
		}

		return $owner;
	}
}
