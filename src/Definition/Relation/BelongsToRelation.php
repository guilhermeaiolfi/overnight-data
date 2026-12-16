<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Relation\Persistence\BelongsToPersistencePlanner;
use ON\Data\Query\Relation\Loader\BelongsToLoader;
use ON\Data\Support\DefinitionNode;

class BelongsToRelation extends AbstractRelation
{
	protected bool $nullable = true;

	protected ?string $loader = BelongsToLoader::class;

	protected ?string $persistencePlanner = BelongsToPersistencePlanner::class;

	/**
	 * @param array<string, mixed> $state
	 */
	final protected function __construct(Definitions|Registry|DefinitionNode $owner, string $name, array $state = [])
	{
		parent::__construct($owner, $name, $state);
		$this->requireCollectionOwner(static::class);
	}

	public function prepareForBuild(DefinitionBuildContext $context): void
	{
		if (count($this->innerKeys) !== 1 || count($this->outerKeys) !== 1) {
			return;
		}

		$parentCollection = $this->requireAuthoringParent(static::class);
		$targetCollection = $context->getCollection($this->collectionName);
		if ($targetCollection === null) {
			return;
		}

		$outerField = $targetCollection->getField($this->outerKeys[0]);
		if ($outerField === null) {
			return;
		}

		$innerName = $this->innerKeys[0];
		if ($parentCollection->hasField($innerName)) {
			return;
		}

		$generated = $parentCollection->field($innerName, $outerField->getType())
			->nullable($this->isNullable())
			->setGeneratedFromRelation($this->getName());

		if ($outerField->isUnsigned()) {
			$generated->unsigned(true);
		}

		if ($outerField->getMaxLength() !== 255) {
			$generated->maxLength($outerField->getMaxLength());
		}

		if ($outerField->getDataType() !== null) {
			$generated->dataType($outerField->getDataType());
		}
	}

	public function validateForBuild(DefinitionBuildContext $context): void
	{
		$target = $this->validateRequiredTargetAndKeys($context);
		parent::validateForBuild($context);

		$parent = $this->requireAuthoringParent(static::class);
		foreach ($this->innerKeys as $index => $innerName) {
			$outerName = $this->outerKeys[$index];
			$innerField = $parent->getField($innerName);
			$outerField = $target->getField($outerName);
			if ($innerField === null || $outerField === null) {
				continue;
			}

			if ($innerField->getType() !== $outerField->getType()) {
				throw new InvalidArgumentException(sprintf(
					'Relation %1$s.%2$s expects %1$s.%3$s (%4$s) to match %5$s.%6$s (%7$s).',
					$parent->getName(),
					$this->getName(),
					$innerName,
					$innerField->getType(),
					$target->getName(),
					$outerName,
					$outerField->getType(),
				));
			}
		}
	}

	public function getForeignKeySpecs(): array
	{
		$parent = $this->requireCollectionOwner(static::class)->getName();

		return [
			new ForeignKeySpec(
				owningCollection: $parent,
				owningFields: $this->getInnerKeys(),
				referencedCollection: $this->getCollectionName(),
				referencedFields: $this->getOuterKeys(),
				sourceLabel: $parent . '.' . $this->getName(),
				enabled: $this->hasForeignKey(),
				onDelete: $this->getExplicitOnDelete(),
				onUpdate: $this->getExplicitOnUpdate(),
			),
		];
	}
}
