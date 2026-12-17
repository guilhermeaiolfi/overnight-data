<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\ORM\Relation\Persistence\ManyToManyPersistencePlanner;
use ON\Data\Query\Relation\Loader\M2MLoader;

/**
 * Many-to-many relation definition owning a lazy {@see M2MThrough} child configuration.
 */
class M2MRelation extends AbstractRelation implements MembershipCollectionsInterface
{
	private ?RelationKeyPairing $keyPairing = null;

	protected static function defaultLoader(): ?string
	{
		return M2MLoader::class;
	}

	protected static function defaultPersistencePlanner(): ?string
	{
		return ManyToManyPersistencePlanner::class;
	}

	public function hasThrough(): bool
	{
		return $this->hasChild('through');
	}

	public function getThrough(): M2MThrough
	{
		$through = $this->getChild('through', M2MThrough::class, 'through');
		if ($through === null) {
			throw new LogicException(sprintf(
				'Relation "%s" is missing through metadata.',
				$this->getName(),
			));
		}

		return $through;
	}

	public function getCardinality(): RelationCardinality
	{
		return RelationCardinality::MANY;
	}

	public function getKeyPairing(): RelationKeyPairing
	{
		if (! $this->isBuilt()) {
			return RelationKeyPairing::from(
				$this->getInnerKeys(),
				$this->getThrough()->getInnerKeys(),
			);
		}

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

	public function through(string $collection): M2MThrough
	{
		$this->assertMutable();
		$through = $this->child('through', M2MThrough::class, M2MThrough::class, 'through');
		$through->collection($collection);

		return $through;
	}

	public function collectionFactory(string $factory): static
	{
		return $this->set('collection_factory', $factory);
	}

	public function getCollectionFactory(): string
	{
		return $this->getString('collection_factory');
	}

	public function validateForBuild(DefinitionBuildContext $context): void
	{
		$parent = $this->requireCollectionParent(static::class);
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

		$throughInnerKeys = $through->rawInnerKeys();
		if ($throughInnerKeys === []) {
			throw new RelationException(sprintf(
				"Many-to-many relation '%s.%s' must define through innerKey().",
				$parent->getName(),
				$this->getName(),
			));
		}

		$throughOuterKeys = $through->rawOuterKeys();
		if ($throughOuterKeys === []) {
			throw new RelationException(sprintf(
				"Many-to-many relation '%s.%s' must define through outerKey().",
				$parent->getName(),
				$this->getName(),
			));
		}

		$innerKeys = $this->rawInnerKeys();
		$outerKeys = $this->rawOuterKeys();

		if (count($innerKeys) !== count($throughInnerKeys)) {
			throw new InvalidArgumentException(sprintf(
				"Many-to-many relation '%s.%s' inner key count mismatch: relation innerKeys has %d entries and through innerKeys has %d.",
				$parent->getName(),
				$this->getName(),
				count($innerKeys),
				count($throughInnerKeys),
			));
		}

		if (count($outerKeys) !== count($throughOuterKeys)) {
			throw new InvalidArgumentException(sprintf(
				"Many-to-many relation '%s.%s' outer key count mismatch: relation outerKeys has %d entries and through outerKeys has %d.",
				$parent->getName(),
				$this->getName(),
				count($outerKeys),
				count($throughOuterKeys),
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

	public function getForeignKeySpecs(): array
	{
		$parent = $this->requireCollectionParent(static::class)->getName();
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
