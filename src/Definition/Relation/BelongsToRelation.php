<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Field\FieldInterface;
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
	final protected function __construct(Registry|DefinitionNode $owner, string $name, array $state = [])
	{
		parent::__construct($owner, $name, $state);
		$this->requireCollectionParent(static::class);
	}

	public function end(): DefinitionInterface
	{
		$this->generateField();

		return parent::end();
	}

	public function generateField(): ?FieldInterface
	{
		$parentCollection = $this->requireCollectionParent(static::class);

		if (count($this->innerKeys) !== 1 || count($this->outerKeys) !== 1) {
			return null;
		}

		$innerName = $this->innerKeys[0];
		$outerField = $this->getOuterField();
		$innerField = $parentCollection->getField($innerName);
		if ($innerField === null) {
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

			return $generated;
		}

		if ($innerField->getType() !== $outerField->getType()) {
			throw new InvalidArgumentException(sprintf(
				'Relation %1$s.%2$s expects %1$s.%3$s (%4$s) to match %5$s.%6$s (%7$s).',
				$parentCollection->getName(),
				$this->getName(),
				$innerName,
				$innerField->getType(),
				$this->getCollectionName(),
				$outerField->getName(),
				$outerField->getType(),
			));
		}

		return $innerField;
	}

	public function getForeignKeySpecs(): array
	{
		$parent = $this->getParent()->getName();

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
