<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\ORM\Relation\Persistence\ManyToManyPersistencePlanner;
use ON\Data\Query\Relation\Loader\M2MLoader;

class M2MRelation extends AbstractRelation implements MembershipCollectionsInterface
{
	protected ?string $loader = M2MLoader::class;

	protected ?string $persistencePlanner = ManyToManyPersistencePlanner::class;

	protected ?M2MThrough $through = null;

	private string $collectionFactory = '';

	/** @var array<string, mixed>|null */
	private ?array $pendingThrough = null;

	public function validateForBuild(DefinitionBuildContext $context): void
	{
		$parent = $this->requireAuthoringParent(static::class);
		$target = $this->validateRequiredTargetAndKeys($context);

		if (! $this->hasThrough()) {
			throw new RelationException(sprintf(
				"Many-to-many relation '%s.%s' must define through().",
				$parent->getName(),
				$this->getName(),
			));
		}

		$through = $this->getThrough();
		$throughCollectionName = $through->getCollectionName();
		if ($throughCollectionName === '') {
			throw new RelationException(sprintf(
				"Many-to-many relation '%s.%s' must define a through collection.",
				$parent->getName(),
				$this->getName(),
			));
		}

		$throughCollection = $context->getCollection($throughCollectionName);
		if ($throughCollection === null) {
			throw new RelationException(sprintf(
				"Many-to-many relation '%s.%s' references unknown through collection '%s'.",
				$parent->getName(),
				$this->getName(),
				$throughCollectionName,
			));
		}

		try {
			$throughInnerKeys = $through->getInnerKeys();
		} catch (LogicException) {
			throw new RelationException(sprintf(
				"Many-to-many relation '%s.%s' must define through innerKey().",
				$parent->getName(),
				$this->getName(),
			));
		}

		try {
			$throughOuterKeys = $through->getOuterKeys();
		} catch (LogicException) {
			throw new RelationException(sprintf(
				"Many-to-many relation '%s.%s' must define through outerKey().",
				$parent->getName(),
				$this->getName(),
			));
		}

		if (count($this->innerKeys) !== count($throughInnerKeys)) {
			throw new InvalidArgumentException(sprintf(
				"Many-to-many relation '%s.%s' inner key count mismatch: relation innerKeys has %d entries and through innerKeys has %d.",
				$parent->getName(),
				$this->getName(),
				count($this->innerKeys),
				count($throughInnerKeys),
			));
		}

		if (count($this->outerKeys) !== count($throughOuterKeys)) {
			throw new InvalidArgumentException(sprintf(
				"Many-to-many relation '%s.%s' outer key count mismatch: relation outerKeys has %d entries and through outerKeys has %d.",
				$parent->getName(),
				$this->getName(),
				count($this->outerKeys),
				count($throughOuterKeys),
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

		foreach ($throughInnerKeys as $throughInnerKey) {
			if (! $throughCollection->hasField($throughInnerKey)) {
				throw new RelationException(sprintf(
					"Many-to-many relation '%s.%s' references missing through inner field '%s.%s'.",
					$parent->getName(),
					$this->getName(),
					$throughCollection->getName(),
					$throughInnerKey,
				));
			}
		}

		foreach ($throughOuterKeys as $throughOuterKey) {
			if (! $throughCollection->hasField($throughOuterKey)) {
				throw new RelationException(sprintf(
					"Many-to-many relation '%s.%s' references missing through outer field '%s.%s'.",
					$parent->getName(),
					$this->getName(),
					$throughCollection->getName(),
					$throughOuterKey,
				));
			}
		}
	}

	protected function exportState(): array
	{
		return array_merge(parent::exportState(), [
			'collection_factory' => $this->collectionFactory,
			'through' => $this->through !== null
				? $this->through->exportDefinition()
				: $this->pendingThrough,
		]);
	}

	protected function hydrateState(array $state): void
	{
		parent::hydrateState($state);

		if (isset($state['collection_factory']) && is_string($state['collection_factory'])) {
			$this->collectionFactory = $state['collection_factory'];
		}

		$this->through = null;
		$this->pendingThrough = isset($state['through']) && is_array($state['through'])
			? $state['through']
			: null;
	}

	public function hasThrough(): bool
	{
		return $this->through !== null || $this->pendingThrough !== null;
	}

	public function getThrough(): M2MThrough
	{
		if ($this->through !== null) {
			return $this->through;
		}

		if ($this->pendingThrough === null) {
			throw new LogicException(sprintf(
				'Relation "%s" is missing through metadata.',
				$this->getName(),
			));
		}

		$this->through = $this->restoreChild('through', $this->pendingThrough, M2MThrough::class, 'through');
		$this->pendingThrough = null;

		return $this->through;
	}

	public function getCardinality(): RelationCardinality
	{
		return RelationCardinality::MANY;
	}

	public function getKeyPairing(): RelationKeyPairing
	{
		return $this->keyPairing ??= RelationKeyPairing::from(
			$this->getInnerKeys(),
			$this->getThrough()->getInnerKeys(),
		);
	}

	public function isJunction(): bool
	{
		return true;
	}

	public function getMembershipCollections(): array
	{
		return $this->hasThrough()
			? [$this->getCollection(), $this->getThrough()->getCollection()]
			: [$this->getCollection()];
	}

	public function outerKey(string|array $fieldName): static
	{
		parent::outerKey($fieldName);
		$this->through?->resetKeyPairing();

		return $this;
	}

	public function through(string $collection): M2MThrough
	{
		$this->assertMutable('through');

		if ($this->through === null) {
			if ($this->pendingThrough !== null) {
				$this->through = $this->restoreChild('through', $this->pendingThrough, M2MThrough::class, 'through');
				$this->pendingThrough = null;
			} else {
				$this->through = $this->createChild('through', M2MThrough::class, M2MThrough::class, 'through');
			}
		}

		$this->through->collection($collection);

		return $this->through;
	}

	public function collectionFactory(string $factory): static
	{
		$this->assertMutable('collectionFactory');
		$this->collectionFactory = $factory;

		return $this;
	}

	public function getCollectionFactory(): string
	{
		return $this->collectionFactory;
	}

	public function getForeignKeySpecs(): array
	{
		$parent = $this->requireCollectionOwner(static::class)->getName();
		$through = $this->getThrough();
		$throughCollection = $through->getCollectionName();
		$label = $parent . '.' . $this->getName();

		return [
			new ForeignKeySpec(
				owningCollection: $throughCollection,
				owningFields: $through->getInnerKeys(),
				referencedCollection: $parent,
				referencedFields: $this->getInnerKeys(),
				sourceLabel: $label,
				enabled: $this->hasForeignKey(),
				onDelete: $this->getExplicitOnDelete(),
				onUpdate: $this->getExplicitOnUpdate(),
			),
			new ForeignKeySpec(
				owningCollection: $throughCollection,
				owningFields: $through->getOuterKeys(),
				referencedCollection: $this->getCollectionName(),
				referencedFields: $this->getOuterKeys(),
				sourceLabel: $label,
				enabled: $this->hasForeignKey(),
				onDelete: $this->getExplicitOnDelete(),
				onUpdate: $this->getExplicitOnUpdate(),
			),
		];
	}
}
