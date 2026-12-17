<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Collection\MutableCollection;
use ON\Data\Definition\Exception\InvalidRelationParentException;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\Internal\RuntimeClassTrait;
use ON\Data\Definition\MutableMetadataTrait;
use ON\Data\Definition\MutablePluginHostTrait;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlannerInterface;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Support\DefinitionNode;

/**
 * Fluent authoring mutators and build-time validation helpers shared by mutable relation subclasses.
 */
trait MutableRelationTrait
{
	use MutableMetadataTrait;
	use MutablePluginHostTrait;

	/** @use RuntimeClassTrait<RelationInterface> */
	use RuntimeClassTrait;

	private const string RUNTIME_TYPE = RelationInterface::class;

	private const string RUNTIME_KIND = 'relation';

	public function prepareForBuild(DefinitionBuildContext $context): void
	{
	}

	public function validateForBuild(DefinitionBuildContext $context): void
	{
		$this->validateBaseRelationForBuild($context);
	}

	public function collection(string $collectionName): static
	{
		$this->collectionName = $collectionName;

		return $this;
	}

	public function nullable(bool $nullable): static
	{
		$this->nullable = $nullable;

		return $this;
	}

	/**
	 * Exclusive related rows exist only for this owner. Removing them from the
	 * relation deletes the target row instead of nulling outer keys.
	 */
	public function exclusive(bool $exclusive): static
	{
		$this->exclusive = $exclusive;

		return $this;
	}

	/**
	 * @param array<array-key, mixed> $where
	 */
	public function where(array $where): static
	{
		$this->where = PlainData::sanitizeArray($where, sprintf('relation.%s.where', $this->getName()));

		return $this;
	}

	/**
	 * @param array<array-key, mixed> $orderBy
	 */
	public function orderBy(array $orderBy): static
	{
		$this->orderBy = PlainData::sanitizeArray($orderBy, sprintf('relation.%s.orderBy', $this->getName()));

		return $this;
	}

	/**
	 * Stored for external schema tools (for example Cycle ORM bridges).
	 * ON\Data Session persistence does not interpret cascade.
	 */
	public function cascade(bool $cascade): static
	{
		$this->cascade = $cascade;

		return $this;
	}

	public function foreignKey(bool $create = true): static
	{
		$this->foreignKey = $create;

		return $this;
	}

	public function onDelete(ForeignKeyAction|string $action): static
	{
		$this->onDelete = $action instanceof ForeignKeyAction ? $action : ForeignKeyAction::fromString($action);

		return $this;
	}

	public function onUpdate(ForeignKeyAction|string $action): static
	{
		$this->onUpdate = $action instanceof ForeignKeyAction ? $action : ForeignKeyAction::fromString($action);

		return $this;
	}

	/**
	 * Stored for external schema tools (for example Cycle ORM bridges).
	 * ON\Data does not implement lazy loading; query relation loading is explicit.
	 */
	public function load(string $load): static
	{
		$this->load = $load;

		return $this;
	}

	/**
	 * @param string|list<string> $fieldName
	 */
	public function innerKey(string|array $fieldName): static
	{
		$normalized = RelationKeyPairing::normalizeFields($fieldName, 'innerKey');
		if (count($normalized) !== count(array_unique($normalized))) {
			throw new InvalidArgumentException("Relation '{$this->getName()}' contains duplicate inner keys.");
		}
		$this->innerKeys = $normalized;
		$this->keyPairing = null;

		return $this;
	}

	/**
	 * @param string|list<string> $fieldName
	 */
	public function outerKey(string|array $fieldName): static
	{
		$normalized = RelationKeyPairing::normalizeFields($fieldName, 'outerKey');
		if (count($normalized) !== count(array_unique($normalized))) {
			throw new InvalidArgumentException("Relation '{$this->getName()}' contains duplicate outer keys.");
		}
		$this->outerKeys = $normalized;
		$this->keyPairing = null;

		return $this;
	}

	public function loader(string $loader): static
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

	public function persistencePlanner(string $planner): static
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

	public function end(): MutableCollection
	{
		$owner = $this->owner();

		if (! $owner instanceof MutableCollection) {
			throw new LogicException(sprintf("Relation '%s' cannot navigate with end() outside authoring.", $this->getName()));
		}

		return $owner;
	}

	public function resetKeyPairing(): void
	{
		$this->keyPairing = null;
	}

	/**
	 * @return class-string<RelationInterface&DefinitionNode>
	 */
	abstract protected function defaultRuntimeClass(): string;

	protected function requireAuthoringParent(string $context): MutableCollection
	{
		$owner = $this->owner();
		if (! $owner instanceof MutableCollection) {
			throw new InvalidRelationParentException(
				sprintf("%s build requires a mutable collection parent, '%s' given.", $context, $owner::class)
			);
		}

		return $owner;
	}

	protected function validateBaseRelationForBuild(DefinitionBuildContext $context): void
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

	protected function validateRequiredTargetAndKeys(DefinitionBuildContext $context): MutableCollection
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
