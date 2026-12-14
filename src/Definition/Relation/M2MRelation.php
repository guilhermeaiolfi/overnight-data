<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use LogicException;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\ORM\Relation\Persistence\ManyToManyPersistencePlanner;
use ON\Data\Query\Relation\Loader\M2MLoader;

class M2MRelation extends AbstractRelation implements MembershipCollectionsInterface
{
	protected ?M2MThrough $through = null;

	protected static function definitionDefaults(): array
	{
		return array_replace(parent::definitionDefaults(), [
			'collection_factory' => '',
			'through' => null,
			'loader' => M2MLoader::class,
			'persistencePlanner' => ManyToManyPersistencePlanner::class,
		]);
	}

	public function hasThrough(): bool
	{
		return isset($this->items['through']) && is_array($this->items['through']);
	}

	public function getThrough(): M2MThrough
	{
		return $this->through ??= $this->restoreThrough()
			?? throw new LogicException(sprintf(
				'Relation "%s" is missing through metadata.',
				$this->getName(),
			));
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

	public function outerKey(string|array $fieldName): self
	{
		parent::outerKey($fieldName);
		$this->through?->resetKeyPairing();

		return $this;
	}

	public function through(string $collection): M2MThrough
	{
		if (! isset($this->items['through']) || ! is_array($this->items['through'])) {
			$this->items['through'] = [];
			$throughItems = &$this->items['through'];
			$this->through = DefinitionFactory::create(
				$this,
				'through',
				$throughItems,
				M2MThrough::class,
				M2MThrough::class,
				'through',
			);
		}

		$this->through ??= $this->restoreThrough();
		$this->through->collection($collection);

		return $this->through;
	}

	public function collectionFactory(string $factory): self
	{
		$this->set('collection_factory', $factory);

		return $this;
	}

	public function getCollectionFactory(): string
	{
		return (string) $this->get('collection_factory');
	}

	public function getForeignKeySpecs(): array
	{
		$parent = $this->getParent()->getName();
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

	protected function initializeRuntimeState(): void
	{
		parent::initializeRuntimeState();
		$this->through = $this->restoreThrough();
	}

	private function restoreThrough(): ?M2MThrough
	{
		if (! isset($this->items['through']) || ! is_array($this->items['through'])) {
			return null;
		}

		$throughItems = &$this->items['through'];

		/** @var M2MThrough $through */
		$through = DefinitionFactory::restore(
			$this,
			'through',
			$throughItems,
			M2MThrough::class,
			'through',
		);

		return $through;
	}
}
