<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Field\FieldInterface;

/** Shared definition for relations with a fixed target collection. */
abstract class AbstractRelation extends RelationDefinition implements FixedTargetRelationInterface
{
	private ?RelationKeyPairing $keyPairing = null;

	public function collection(string $collectionName): static
	{
		return $this->set('collectionName', $collectionName);
	}

	public function getCollectionName(): string
	{
		return $this->getString('collectionName');
	}

	public function getCollection(): CollectionInterface
	{
		$name = $this->getCollectionName();
		$collection = $this->collectionLookup()->resolveCollection($name);
		if ($collection === null) {
			throw new LogicException("Target collection {$name} is not registered.");
		}

		return $collection;
	}

	/**
	 * @param string|list<string> $fieldName
	 */
	public function outerKey(string|array $fieldName): static
	{
		$this->assertMutable();
		$normalized = RelationKeyPairing::normalizeFields($fieldName, 'outerKey');
		if (count($normalized) !== count(array_unique($normalized))) {
			throw new InvalidArgumentException("Relation '{$this->getName()}' contains duplicate outer keys.");
		}

		return $this->set('outer_keys', $normalized);
	}

	/**
	 * @return string|list<string>
	 */
	public function getOuterKey(): string|array
	{
		$keys = $this->getOuterKeys();
		if (count($keys) !== 1) {
			throw new LogicException('getOuterKey() is only available for single-key relations. Use getOuterKeys() instead.');
		}

		return $keys[0];
	}

	/**
	 * @return list<string>
	 */
	public function getOuterKeys(): array
	{
		/** @var list<string> $keys */
		$keys = $this->getArray('outer_keys');
		if ($keys === []) {
			throw new LogicException("Outer key is not defined for relation {$this->getName()}.");
		}

		return $keys;
	}

	public function getOuterField(): FieldInterface
	{
		$keys = $this->getOuterKeys();
		if (count($keys) !== 1) {
			throw new LogicException('getOuterField() is only available for single-key relations. Use getOuterKeys() instead.');
		}

		return $this->getCollection()->getFields()->get($keys[0]);
	}

	public function getKeyPairing(): RelationKeyPairing
	{
		if (! $this->isBuilt()) {
			return RelationKeyPairing::from($this->getInnerKeys(), $this->getOuterKeys());
		}

		return $this->keyPairing ??= RelationKeyPairing::from(
			$this->getInnerKeys(),
			$this->getOuterKeys(),
		);
	}

	public function validate(DefinitionBuildContext $context): void
	{
		$parent = $this->requireCollectionParent(static::class);
		$collectionName = $this->getCollectionName();

		$target = null;
		if ($collectionName !== '') {
			$target = $context->getCollection($collectionName);
			if ($target === null) {
				throw new RelationException(sprintf(
					"Relation '%s.%s' references unknown target collection '%s'.",
					$parent->getName(),
					$this->getName(),
					$collectionName,
				));
			}
		}

		$innerKeys = $this->rawInnerKeys();
		$outerKeys = $this->rawOuterKeys();

		if ($innerKeys !== [] && $outerKeys !== [] && count($innerKeys) !== count($outerKeys)) {
			throw new InvalidArgumentException(sprintf(
				"Relation '%s.%s' key count mismatch: innerKeys has %d entries and outerKeys has %d.",
				$parent->getName(),
				$this->getName(),
				count($innerKeys),
				count($outerKeys),
			));
		}

		parent::validate($context);

		if ($target !== null) {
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
			if ($innerKeys !== [] && $outerKeys !== []) {
				$this->getKeyPairing()->assertCompatible($parent, $target, $this->getName());
			}
		}
	}

	/**
	 * @return list<string>
	 */
	protected function rawOuterKeys(): array
	{
		/** @var list<string> $keys */
		$keys = $this->getArray('outer_keys');

		return $keys;
	}

	protected function validateRequiredTargetAndKeys(DefinitionBuildContext $context): Collection
	{
		$parent = $this->requireCollectionParent(static::class);
		$collectionName = $this->getCollectionName();

		if ($collectionName === '') {
			throw new RelationException(sprintf(
				"Relation '%s.%s' must define a target collection.",
				$parent->getName(),
				$this->getName(),
			));
		}

		$target = $context->getCollection($collectionName);
		if ($target === null) {
			throw new RelationException(sprintf(
				"Relation '%s.%s' references unknown target collection '%s'.",
				$parent->getName(),
				$this->getName(),
				$collectionName,
			));
		}

		if ($this->rawInnerKeys() === []) {
			throw new RelationException(sprintf(
				"Relation '%s.%s' must define innerKey().",
				$parent->getName(),
				$this->getName(),
			));
		}

		if ($this->rawOuterKeys() === []) {
			throw new RelationException(sprintf(
				"Relation '%s.%s' must define outerKey().",
				$parent->getName(),
				$this->getName(),
			));
		}

		return $target;
	}
}
