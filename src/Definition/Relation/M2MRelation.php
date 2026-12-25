<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Field\FieldInterface;

/**
 * Many-to-many relation definition owning a lazy {@see M2MThrough} child configuration.
 */
class M2MRelation extends AbstractRelation implements CollectionContributorInterface, RelationResultSourceInterface, RelationSchemaResolverInterface
{
	use ResolvesRelationSchema;

	public function resolveMember(string $name): FieldInterface|RelationInterface|ExposedField|DeferredMember|null
	{
		$member = parent::resolveMember($name);
		if (! $this->hasThrough()) {
			return $member;
		}
		$through = $this->getThrough();
		$writable = $through->getExposedFields()[$name] ?? null;
		if ($writable === null) {
			return $member;
		}
		if ($member !== null && ! $member instanceof DeferredMember) {
			throw new RelationException("Ambiguous exposed field '{$name}'.");
		}

		$field = $through->getCollection()->getField($name) ?? throw new RelationException("Unknown membership field '{$name}'.");

		return new ExposedField($this, $field, $writable);
	}

	private ?RelationKeyPairing $keyPairing = null;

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

	public function hasResultFilter(): bool
	{
		return ! $this->hasThrough() || $this->getThrough()->getWhere() !== [];
	}

	public function getResultRelation(): ?RelationInterface
	{
		return $this->hasThrough() ? $this->getThrough()->getTargetRelation() : null;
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

	public function contributeCollections(DefinitionBuildContext $context): void
	{
		if (! $this->hasThrough()) {
			return;
		}
		$through = $this->getThrough();
		$name = $through->getCollectionName();
		$inner = $through->rawInnerKeys();
		$outer = $through->rawOuterKeys();
		$target = $context->getCollection($this->getCollectionName());
		if ($name === '' || $target === null || ! $inner || ! $outer
			|| count($inner) !== count($this->rawInnerKeys()) || count($outer) !== count($this->rawOuterKeys())) {
			return;
		}

		$source = $this->requireCollectionParent(static::class);
		$pivot = $context->getCollection($name);
		$keys = array_values(array_unique([...$inner, ...$outer]));
		if ($pivot === null) {
			$pivot = $context->ensureCollection($name)->database($source->getDatabase())->primaryKey(...$keys);
		}
		if ($pivot->isGenerated()) {
			if ($pivot->getDatabase() !== $source->getDatabase() || $pivot->getDatabase() !== $target->getDatabase()) {
				throw new RelationException("Declare pivot '{$name}' explicitly for endpoints on different databases.");
			}
			$primary = $pivot->getPrimaryKey();
			if (array_diff($keys, $primary) || array_diff($primary, $keys)) {
				throw new RelationException("Conflicting keys for generated pivot '{$name}'.");
			}
			$this->endpoint($pivot, $source, $inner, $this->getInnerKeys(), $keys);
		}
		$link = $this->endpoint($pivot, $target, $outer, $this->getOuterKeys(), $keys);
		if ($link !== null) {
			$through->bindTargetRelation($link);
		}
	}

	private function endpoint(Collection $pivot, Collection $target, array $local, array $remote, array $reserved): ?BelongsToRelation
	{
		foreach ($pivot->getRelations() as $candidate) {
			if (! $candidate instanceof BelongsToRelation || $candidate->rawInnerKeys() !== $local || $candidate->getWhere() !== []) {
				continue;
			}
			if ($candidate->getCollectionName() === $target->getName() && $candidate->rawOuterKeys() === $remote) {
				return $candidate;
			}
			if ($pivot->isGenerated()) {
				throw new RelationException("Conflicting endpoint on generated pivot '{$pivot->getName()}'.");
			}
		}

		// Explicit collections expose only the relations declared by their author.
		if (! $pivot->isGenerated()) {
			return null;
		}

		$base = preg_replace('/(?<!s)s$/', '', $target->getName()) ?: $target->getName();
		$name = $base;
		for ($i = 2; in_array($name, $reserved, true) || $pivot->hasField($name) || $pivot->hasRelation($name); $i++) {
			$name = $base . $i;
		}

		// The M2M declaration owns DDL options for both constraints.
		/** @var PivotEndpoint $link */
		$link = $pivot->relation($name, PivotEndpoint::class);

		return $link->collection($target->getName())->innerKey($local)->outerKey($remote)->nullable(false)->foreignKey(false);
	}

	public function validate(DefinitionBuildContext $context): void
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
		if ($through->getExposedFields() !== []) {
			if ($throughCollection->isGenerated() || ! $throughCollection->hasPrimaryKey()) {
				throw new RelationException("Exposing fields requires a declared pivot with a primary key on '{$this->getName()}'.");
			}
			$keys = [...$throughInnerKeys, ...$throughOuterKeys, ...$throughCollection->getPrimaryKey()];
			foreach ($through->getExposedFields() as $name => $writable) {
				if (! is_string($name) || ! $throughCollection->hasField($name) || $target->hasField($name) || $target->hasRelation($name)) {
					throw new RelationException("Unknown or ambiguous exposed field '{$name}' on '{$this->getName()}'.");
				}
				if ($writable) {
					foreach ($keys as $key) {
						if ($throughCollection->getField($name)->getColumn() === $throughCollection->getField($key)->getColumn()) {
							throw new RelationException("Cannot expose membership key '{$name}' for writes.");
						}
					}
				}
			}
		}
		$through->getTargetRelation()->validate($context);
	}

	protected function createSchema(array $sourceValues): RelationSchema
	{
		return new RelationSchema(
			$this->requireCollectionParent(static::class),
			$this->getThrough()->getCollection(),
			$this->getKeyPairing(),
			RelationCardinality::MANY,
			ReferenceSide::TARGET,
		);
	}

	public function getForeignKeySpecs(): array
	{
		return [
			ForeignKeySpec::fromSchema($this->resolveSchema(), $this),
			ForeignKeySpec::fromSchema($this->getThrough()->resolveSchema(), $this),
		];
	}
}
