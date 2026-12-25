<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Exception\RelationException;

/** A discriminator selects the collection whose primary key the owner references. */
class MorphToRelation extends RelationDefinition implements RelationResolverInputs, RelationSchemaResolverInterface
{
	public function getResolverFields(): array
	{
		return [$this->getDiscriminator()];
	}

	public function discriminator(string $field): static
	{
		return $this->set('discriminator', $field);
	}

	public function getDiscriminator(): string
	{
		return $this->getString('discriminator');
	}

	/** @param array<int|string, string> $targets */
	public function targets(array $targets): static
	{
		foreach ($targets as $name) {
			if (! is_string($name) || trim($name) === '') {
				throw new RelationException('Morph targets must be non-empty collection names.');
			}
		}

		return $this->set('targets', $targets);
	}

	protected function targetName(int|string $type): ?string
	{
		return $this->getArray('targets')[$type] ?? null;
	}

	public function validate(DefinitionBuildContext $context): void
	{
		parent::validate($context);
		$owner = $this->requireCollectionParent(static::class);
		if (! $owner->hasField($this->getDiscriminator()) || $this->rawInnerKeys() === []) {
			throw new RelationException("Relation '{$this->getName()}' requires a discriminator field and inner key.");
		}
	}

	public function hasForeignKey(): bool
	{
		return false;
	}

	public function isDynamic(): bool
	{
		return true;
	}

	final public function resolveSchema(array $sourceValues = []): RelationSchema
	{
		$type = $sourceValues[$this->getDiscriminator()] ?? null;
		$name = is_int($type) || is_string($type) ? $this->targetName($type) : null;
		$target = $name === null ? null : $this->collectionLookup()->getCollection($name);
		if ($target === null || ! $target->hasPrimaryKey()) {
			throw new RelationException("Unknown or unkeyed destination for relation '{$this->getName()}'.");
		}

		if (count($this->getInnerKeys()) !== count($target->getPrimaryKey())) {
			throw new RelationException("Relation '{$this->getName()}' has incompatible keys for '{$target->getName()}'.");
		}

		return new RelationSchema(
			$this->requireCollectionParent(static::class),
			$target,
			RelationKeyPairing::from($this->getInnerKeys(), $target->getPrimaryKey()),
			RelationCardinality::SINGLE,
			ReferenceSide::SOURCE,
		);
	}
}
