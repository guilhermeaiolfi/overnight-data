<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use LogicException;
use ON\Data\ORM\Relation\Persistence\ManyToManyPersistencePlanner;
use ON\Data\Query\Relation\Loader\M2MLoader;

/**
 * Structurally read-only runtime many-to-many relation definition.
 */
class M2MRelation extends AbstractRelation implements MembershipCollectionsInterface
{
	protected ?string $loader = M2MLoader::class;

	protected ?string $persistencePlanner = ManyToManyPersistencePlanner::class;

	protected ?M2MThrough $through = null;

	protected string $collectionFactory = '';

	/** @var array<string, mixed>|null */
	protected ?array $pendingThrough = null;

	protected function exportState(): array
	{
		return array_merge(parent::exportState(), [
			'collection_factory' => $this->collectionFactory,
			'through' => $this->through !== null
				? $this->through->exportDefinition()
				: $this->pendingThrough,
		]);
	}

	protected function exportRuntimeState(): array
	{
		$state = parent::exportRuntimeState();
		$state['through'] = $this->exportRuntimeChild(
			'through',
			$this->through,
			$this->pendingThrough,
			M2MThrough::class,
			'through',
		);

		return $state;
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
