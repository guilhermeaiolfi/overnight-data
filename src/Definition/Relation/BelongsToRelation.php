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

/**
 * Belongs-to relation definition. Generates missing local foreign-key fields during {@see Definitions::build()}.
 */
class BelongsToRelation extends AbstractRelation
{
	/**
	 * @param array<string, mixed> $values
	 * @param array<string, array<string, mixed>> $rawChildren
	 * @param array<string, array<string, mixed>> $rawPlugins
	 * @param array<string, mixed> $extraState
	 */
	protected function __construct(
		Definitions|Registry|DefinitionNode $owner,
		string $name,
		array $values = [],
		array $rawChildren = [],
		array $rawPlugins = [],
		array $extraState = [],
	) {
		parent::__construct($owner, $name, $values, $rawChildren, $rawPlugins, $extraState);
		$this->requireCollectionParent(static::class);
	}

	protected static function defaultNullable(): bool
	{
		return true;
	}

	protected static function defaultLoader(): ?string
	{
		return BelongsToLoader::class;
	}

	protected static function defaultPersistencePlanner(): ?string
	{
		return BelongsToPersistencePlanner::class;
	}

	public function prepareForBuild(DefinitionBuildContext $context): void
	{
		$innerKeys = $this->rawInnerKeys();
		$outerKeys = $this->rawOuterKeys();
		if (count($innerKeys) !== 1 || count($outerKeys) !== 1) {
			return;
		}

		$parentCollection = $this->requireCollectionParent(static::class);
		$targetCollection = $context->getCollection($this->getCollectionName());
		if ($targetCollection === null) {
			return;
		}

		$outerField = $targetCollection->getField($outerKeys[0]);
		if ($outerField === null) {
			return;
		}

		$innerName = $innerKeys[0];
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
		$this->validateBaseRelationForBuild($context);

		$parent = $this->requireCollectionParent(static::class);
		$outerKeys = $this->rawOuterKeys();
		foreach ($this->rawInnerKeys() as $index => $innerName) {
			$outerName = $outerKeys[$index];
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
		$parent = $this->requireCollectionParent(static::class)->getName();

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
