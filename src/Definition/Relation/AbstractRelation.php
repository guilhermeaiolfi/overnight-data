<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Exception\InvalidRelationParentException;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\MetadataTrait;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlannerInterface;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Support\DefinitionNode;

/**
 * Shared base class for relation definitions.
 */
abstract class AbstractRelation extends DefinitionNode implements RelationInterface, BuildableRelationInterface
{
	use MetadataTrait;

	private ?RelationKeyPairing $keyPairing = null;

	protected static function defaultNullable(): bool
	{
		return false;
	}

	/**
	 * @return class-string<LoaderInterface>|null
	 */
	protected static function defaultLoader(): ?string
	{
		return null;
	}

	/**
	 * @return class-string<RelationPersistencePlannerInterface>|null
	 */
	protected static function defaultPersistencePlanner(): ?string
	{
		return null;
	}

	public function getParent(): DefinitionInterface
	{
		$owner = $this->owner();

		if (! $owner instanceof DefinitionInterface) {
			throw new LogicException(sprintf("Relation '%s' parent is invalid.", $this->getName()));
		}

		return $owner;
	}

	public function collection(string $collectionName): static
	{
		return $this->set('collectionName', $collectionName);
	}

	public function getCollectionName(): string
	{
		return $this->getString('collectionName');
	}

	public function getCollection(): CollectionInterface
	{
		$name = $this->getCollectionName();
		$collection = $this->collectionLookup()->getCollection($name);
		if ($collection === null) {
			throw new LogicException("Target collection {$name} is not registered.");
		}

		return $collection;
	}

	public function nullable(bool $nullable): static
	{
		return $this->set('nullable', $nullable);
	}

	public function isNullable(): bool
	{
		return $this->getBool('nullable', static::defaultNullable());
	}

	/**
	 * Exclusive related rows exist only for this owner. Removing them from the
	 * relation deletes the target row instead of nulling outer keys.
	 */
	public function exclusive(bool $exclusive): static
	{
		return $this->set('exclusive', $exclusive);
	}

	public function isExclusive(): bool
	{
		return $this->getBool('exclusive');
	}

	/**
	 * @param array<array-key, mixed> $where
	 */
	public function where(array $where): static
	{
		return $this->set('where', $where);
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getWhere(): array
	{
		return $this->getArray('where');
	}

	/**
	 * @param array<array-key, mixed> $orderBy
	 */
	public function orderBy(array $orderBy): static
	{
		return $this->set('orderBy', $orderBy);
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getOrderBy(): array
	{
		return $this->getArray('orderBy');
	}

	/**
	 * Stored for external schema tools. ON\Data Session persistence does not interpret cascade.
	 */
	public function cascade(bool $cascade): static
	{
		return $this->set('cascade', $cascade);
	}

	public function isCascade(): bool
	{
		return $this->getBool('cascade', true);
	}

	public function foreignKey(bool $create = true): static
	{
		return $this->set('foreign_key', $create);
	}

	public function hasForeignKey(): bool
	{
		return $this->getBool('foreign_key', true);
	}

	public function onDelete(ForeignKeyAction|string $action): static
	{
		$this->assertMutable();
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
		if ($value === null || $value === '') {
			return null;
		}

		return ForeignKeyAction::fromString($value);
	}

	public function onUpdate(ForeignKeyAction|string $action): static
	{
		$this->assertMutable();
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
		if ($value === null || $value === '') {
			return null;
		}

		return ForeignKeyAction::fromString($value);
	}

	/**
	 * @return list<ForeignKeySpec>
	 */
	public function getForeignKeySpecs(): array
	{
		return [];
	}

	/**
	 * Stored for external schema tools. ON\Data does not implement implicit lazy loading.
	 */
	public function load(string $load): static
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
	public function innerKey(string|array $fieldName): static
	{
		$this->assertMutable();
		$normalized = RelationKeyPairing::normalizeFields($fieldName, 'innerKey');
		if (count($normalized) !== count(array_unique($normalized))) {
			throw new InvalidArgumentException("Relation '{$this->getName()}' contains duplicate inner keys.");
		}

		return $this->set('inner_keys', $normalized);
	}

	/**
	 * @return string|list<string>
	 */
	public function getInnerKey(): string|array
	{
		$keys = $this->getInnerKeys();
		if (count($keys) !== 1) {
			throw new LogicException('getInnerKey() is only available for single-key relations. Use getInnerKeys() instead.');
		}

		return $keys[0];
	}

	/**
	 * @return list<string>
	 */
	public function getInnerKeys(): array
	{
		/** @var list<string> $keys */
		$keys = $this->getArray('inner_keys');
		if ($keys === []) {
			throw new LogicException("Inner key is not defined for relation {$this->getName()}.");
		}

		return $keys;
	}

	public function getInnerField(): FieldInterface
	{
		$keys = $this->getInnerKeys();
		if (count($keys) !== 1) {
			throw new LogicException('getInnerField() is only available for single-key relations. Use getInnerKeys() instead.');
		}

		return $this->getParent()->getFields()->get($keys[0]);
	}

	/**
	 * @param string|list<string> $fieldName
	 */
	public function outerKey(string|array $fieldName): static
	{
		$this->assertMutable();
		$normalized = RelationKeyPairing::normalizeFields($fieldName, 'outerKey');
		if (count($normalized) !== count(array_unique($normalized))) {
			throw new InvalidArgumentException("Relation '{$this->getName()}' contains duplicate outer keys.");
		}

		return $this->set('outer_keys', $normalized);
	}

	/**
	 * @return string|list<string>
	 */
	public function getOuterKey(): string|array
	{
		$keys = $this->getOuterKeys();
		if (count($keys) !== 1) {
			throw new LogicException('getOuterKey() is only available for single-key relations. Use getOuterKeys() instead.');
		}

		return $keys[0];
	}

	/**
	 * @return list<string>
	 */
	public function getOuterKeys(): array
	{
		/** @var list<string> $keys */
		$keys = $this->getArray('outer_keys');
		if ($keys === []) {
			throw new LogicException("Outer key is not defined for relation {$this->getName()}.");
		}

		return $keys;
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
		if (! $this->isBuilt()) {
			return RelationKeyPairing::from($this->getInnerKeys(), $this->getOuterKeys());
		}

		return $this->keyPairing ??= RelationKeyPairing::from(
			$this->getInnerKeys(),
			$this->getOuterKeys(),
		);
	}

	public function loader(string $loader): static
	{
		$this->assertMutable();
		if (! is_a($loader, LoaderInterface::class, true)) {
			throw new InvalidArgumentException(sprintf(
				'Relation "%s" loader must implement %s.',
				$this->getName(),
				LoaderInterface::class,
			));
		}

		return $this->set('loader', $loader);
	}

	/**
	 * @return class-string<LoaderInterface>
	 */
	public function getLoader(): string
	{
		$value = $this->has('loader')
			? $this->getNullableString('loader')
			: static::defaultLoader();

		if ($value === null || $value === '') {
			throw new LogicException(sprintf('Relation "%s" does not define a loader.', $this->getName()));
		}

		if (! is_a($value, LoaderInterface::class, true)) {
			throw new InvalidArgumentException(sprintf(
				'Relation "%s" loader must implement %s.',
				$this->getName(),
				LoaderInterface::class,
			));
		}

		/** @var class-string<LoaderInterface> $value */
		return $value;
	}

	public function persistencePlanner(string $planner): static
	{
		$this->assertMutable();
		if (! is_a($planner, RelationPersistencePlannerInterface::class, true)) {
			throw new InvalidArgumentException(sprintf(
				'Relation "%s" persistence planner must implement %s.',
				$this->getName(),
				RelationPersistencePlannerInterface::class,
			));
		}

		return $this->set('persistencePlanner', $planner);
	}

	/**
	 * @return class-string<RelationPersistencePlannerInterface>|null
	 */
	public function getPersistencePlanner(): ?string
	{
		$value = $this->has('persistencePlanner')
			? $this->getNullableString('persistencePlanner')
			: static::defaultPersistencePlanner();

		if ($value === null) {
			return null;
		}

		if ($value === '' || ! is_a($value, RelationPersistencePlannerInterface::class, true)) {
			throw new InvalidArgumentException(sprintf(
				'Relation "%s" persistence planner must implement %s.',
				$this->getName(),
				RelationPersistencePlannerInterface::class,
			));
		}

		/** @var class-string<RelationPersistencePlannerInterface> $value */
		return $value;
	}

	public function getCardinality(): RelationCardinality
	{
		return RelationCardinality::SINGLE;
	}

	public function isJunction(): bool
	{
		return false;
	}

	public function end(): Collection
	{
		return $this->requireCollectionParent(static::class);
	}

	public function prepareForBuild(DefinitionBuildContext $context): void
	{
		unset($context);
	}

	public function validateForBuild(DefinitionBuildContext $context): void
	{
		$this->validateBaseRelationForBuild($context);
	}

	protected function requireCollectionParent(string $context): Collection
	{
		$owner = $this->owner();
		if (! $owner instanceof Collection) {
			throw new InvalidRelationParentException(
				sprintf("%s requires a collection parent, '%s' given.", $context, $owner::class)
			);
		}

		return $owner;
	}

	/**
	 * @return list<string>
	 */
	protected function rawInnerKeys(): array
	{
		/** @var list<string> $keys */
		$keys = $this->getArray('inner_keys');

		return $keys;
	}

	/**
	 * @return list<string>
	 */
	protected function rawOuterKeys(): array
	{
		/** @var list<string> $keys */
		$keys = $this->getArray('outer_keys');

		return $keys;
	}

	protected function validateBaseRelationForBuild(DefinitionBuildContext $context): void
	{
		$parent = $this->requireCollectionParent(static::class);
		$collectionName = $this->getCollectionName();

		$target = null;
		if ($collectionName !== '') {
			$target = $context->getCollection($collectionName);
			if ($target === null) {
				throw new RelationException(sprintf(
					"Relation '%s.%s' references unknown target collection '%s'.",
					$parent->getName(),
					$this->getName(),
					$collectionName,
				));
			}
		}

		$innerKeys = $this->rawInnerKeys();
		$outerKeys = $this->rawOuterKeys();

		if ($innerKeys !== [] && $outerKeys !== [] && count($innerKeys) !== count($outerKeys)) {
			throw new InvalidArgumentException(sprintf(
				"Relation '%s.%s' key count mismatch: innerKeys has %d entries and outerKeys has %d.",
				$parent->getName(),
				$this->getName(),
				count($innerKeys),
				count($outerKeys),
			));
		}

		foreach ($innerKeys as $innerKey) {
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
			foreach ($outerKeys as $outerKey) {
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

	protected function validateRequiredTargetAndKeys(DefinitionBuildContext $context): Collection
	{
		$parent = $this->requireCollectionParent(static::class);
		$collectionName = $this->getCollectionName();

		if ($collectionName === '') {
			throw new RelationException(sprintf(
				"Relation '%s.%s' must define a target collection.",
				$parent->getName(),
				$this->getName(),
			));
		}

		$target = $context->getCollection($collectionName);
		if ($target === null) {
			throw new RelationException(sprintf(
				"Relation '%s.%s' references unknown target collection '%s'.",
				$parent->getName(),
				$this->getName(),
				$collectionName,
			));
		}

		if ($this->rawInnerKeys() === []) {
			throw new RelationException(sprintf(
				"Relation '%s.%s' must define innerKey().",
				$parent->getName(),
				$this->getName(),
			));
		}

		if ($this->rawOuterKeys() === []) {
			throw new RelationException(sprintf(
				"Relation '%s.%s' must define outerKey().",
				$parent->getName(),
				$this->getName(),
			));
		}

		return $target;
	}
}
