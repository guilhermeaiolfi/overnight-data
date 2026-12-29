<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\DefinitionNode;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;

/**
 * Belongs-to relation definition. Generates missing local foreign-key fields during {@see Definitions::build()}.
 */
class BelongsToRelation extends AbstractRelation implements RelationSchemaResolverInterface
{
	use ResolvesRelationSchema;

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

	public function generate(DefinitionBuildContext $context): void
	{
		if (count($this->rawInnerKeys()) === 1) {
			$this->generateKeyFields($context);
		}
	}

	protected function generateKeyFields(DefinitionBuildContext $context): void
	{
		$innerKeys = $this->rawInnerKeys();
		$outerKeys = $this->rawOuterKeys();
		if (count($innerKeys) !== count($outerKeys)) {
			return;
		}

		$parentCollection = $this->requireCollectionParent(static::class);
		$targetCollection = $context->getCollection($this->getCollectionName());
		if ($targetCollection === null) {
			return;
		}

		foreach ($innerKeys as $index => $innerName) {
			$outerField = $targetCollection->getField($outerKeys[$index]);
			if ($outerField === null) {
				continue;
			}

			if ($parentCollection->hasField($innerName)) {
				continue;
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
	}

	public function validate(DefinitionBuildContext $context): void
	{
		$target = $this->validateRequiredTargetAndKeys($context);
		parent::validate($context);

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

	protected function createSchema(array $sourceValues): RelationSchema
	{
		return new RelationSchema(
			$this->requireCollectionParent(static::class),
			$this->getCollection(),
			$this->getKeyPairing(),
			RelationCardinality::SINGLE,
			ReferenceSide::SOURCE,
		);
	}

	public function getForeignKeySpecs(): array
	{
		return [ForeignKeySpec::fromSchema($this->resolveSchema(), $this)];
	}

	public function foreignKeyOnOwner(): bool
	{
		return true;
	}
}
