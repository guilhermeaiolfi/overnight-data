<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\MutableDefinitionInterface;

/**
 * Mutable authoring many-to-many relation. Builds into read-only {@see M2MRelation}.
 */
class MutableM2MRelation extends M2MRelation implements MutableDefinitionInterface, BuildableRelationInterface
{
	use MutableRelationTrait {
		outerKey as private setOuterKey;
	}

	public function getThrough(): MutableM2MThrough
	{
		$through = parent::getThrough();
		if (! $through instanceof MutableM2MThrough) {
			throw new LogicException(sprintf('Relation "%s" through metadata must be mutable during authoring.', $this->getName()));
		}

		return $through;
	}

	/**
	 * @param string|list<string> $fieldName
	 */
	public function outerKey(string|array $fieldName): static
	{
		$this->setOuterKey($fieldName);
		if ($this->through instanceof MutableM2MThrough) {
			$this->through->resetKeyPairing();
		}

		return $this;
	}

	public function through(string $collection): MutableM2MThrough
	{
		if ($this->through === null) {
			if ($this->pendingThrough !== null) {
				$this->through = $this->restoreChild('through', $this->pendingThrough, MutableM2MThrough::class, 'through');
				$this->pendingThrough = null;
			} else {
				$this->through = $this->createChild('through', MutableM2MThrough::class, MutableM2MThrough::class, 'through');
			}
		}

		if (! $this->through instanceof MutableM2MThrough) {
			throw new LogicException(sprintf('Relation "%s" through metadata must be mutable during authoring.', $this->getName()));
		}

		$this->through->collection($collection);

		return $this->through;
	}

	public function collectionFactory(string $factory): static
	{
		$this->collectionFactory = $factory;

		return $this;
	}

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

	protected function defaultRuntimeClass(): string
	{
		return M2MRelation::class;
	}
}
