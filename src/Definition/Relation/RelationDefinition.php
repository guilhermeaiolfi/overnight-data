<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\DefinitionNode;
use ON\Data\Definition\Exception\InvalidRelationParentException;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\MetadataTrait;

/**
 * Shared base class for relation definitions.
 */
abstract class RelationDefinition extends DefinitionNode implements RelationInterface, BuildableRelationInterface
{
	use MetadataTrait;
	use ResolvesRelationMembers;

	protected static function defaultNullable(): bool
	{
		return false;
	}

	public function getParent(): DefinitionInterface
	{
		$owner = $this->owner();

		if (! $owner instanceof DefinitionInterface) {
			throw new LogicException(sprintf("Relation '%s' parent is invalid.", $this->getName()));
		}

		return $owner;
	}

	public function nullable(bool $nullable): static
	{
		return $this->set('nullable', $nullable);
	}

	public function isNullable(): bool
	{
		return $this->getBool('nullable', static::defaultNullable());
	}

	/**
	 * Exclusive related rows exist only for this owner. Removing them from the
	 * relation deletes the target row instead of nulling outer keys.
	 */
	public function exclusive(bool $exclusive): static
	{
		return $this->set('exclusive', $exclusive);
	}

	public function isExclusive(): bool
	{
		return $this->getBool('exclusive');
	}

	/**
	 * @param array<array-key, mixed> $where
	 */
	public function where(array $where): static
	{
		return $this->set('where', $where);
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getWhere(): array
	{
		return $this->getArray('where');
	}

	/**
	 * @param array<array-key, mixed> $orderBy
	 */
	public function orderBy(array $orderBy): static
	{
		return $this->set('orderBy', $orderBy);
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getOrderBy(): array
	{
		return $this->getArray('orderBy');
	}

	/**
	 * Stored for external schema tools. ON\Data Session persistence does not interpret cascade.
	 */
	public function cascade(bool $cascade): static
	{
		return $this->set('cascade', $cascade);
	}

	public function isCascade(): bool
	{
		return $this->getBool('cascade', true);
	}

	public function foreignKey(bool $create = true): static
	{
		return $this->set('foreign_key', $create);
	}

	public function hasForeignKey(): bool
	{
		return $this->getBool('foreign_key', true);
	}

	public function onDelete(ForeignKeyAction|string $action): static
	{
		$this->assertMutable();
		$resolved = $action instanceof ForeignKeyAction ? $action : ForeignKeyAction::fromString($action);

		return $this->set('on_delete', $resolved->value);
	}

	public function getOnDelete(): ForeignKeyAction
	{
		return $this->getExplicitOnDelete() ?? ForeignKeyAction::NO_ACTION;
	}

	public function getExplicitOnDelete(): ?ForeignKeyAction
	{
		$value = $this->getNullableString('on_delete');
		if ($value === null || $value === '') {
			return null;
		}

		return ForeignKeyAction::fromString($value);
	}

	public function onUpdate(ForeignKeyAction|string $action): static
	{
		$this->assertMutable();
		$resolved = $action instanceof ForeignKeyAction ? $action : ForeignKeyAction::fromString($action);

		return $this->set('on_update', $resolved->value);
	}

	public function getOnUpdate(): ForeignKeyAction
	{
		return $this->getExplicitOnUpdate() ?? ForeignKeyAction::NO_ACTION;
	}

	public function getExplicitOnUpdate(): ?ForeignKeyAction
	{
		$value = $this->getNullableString('on_update');
		if ($value === null || $value === '') {
			return null;
		}

		return ForeignKeyAction::fromString($value);
	}

	/**
	 * @return list<ForeignKeySpec>
	 */
	public function getForeignKeySpecs(): array
	{
		return [];
	}

	/**
	 * Stored for external schema tools. ON\Data does not implement implicit lazy loading.
	 */
	public function load(string $load): static
	{
		return $this->set('load', $load);
	}

	public function getLoadStrategy(): string
	{
		return $this->getString('load', 'lazy');
	}

	/**
	 * @param string|list<string> $fieldName
	 */
	public function innerKey(string|array $fieldName): static
	{
		$this->assertMutable();
		$normalized = RelationKeyPairing::normalizeFields($fieldName, 'innerKey');
		if (count($normalized) !== count(array_unique($normalized))) {
			throw new InvalidArgumentException("Relation '{$this->getName()}' contains duplicate inner keys.");
		}

		return $this->set('inner_keys', $normalized);
	}

	/**
	 * @return string|list<string>
	 */
	public function getInnerKey(): string|array
	{
		$keys = $this->getInnerKeys();
		if (count($keys) !== 1) {
			throw new LogicException('getInnerKey() is only available for single-key relations. Use getInnerKeys() instead.');
		}

		return $keys[0];
	}

	/**
	 * @return list<string>
	 */
	public function getInnerKeys(): array
	{
		/** @var list<string> $keys */
		$keys = $this->getArray('inner_keys');
		if ($keys === []) {
			throw new LogicException("Inner key is not defined for relation {$this->getName()}.");
		}

		return $keys;
	}

	public function getInnerField(): FieldInterface
	{
		$keys = $this->getInnerKeys();
		if (count($keys) !== 1) {
			throw new LogicException('getInnerField() is only available for single-key relations. Use getInnerKeys() instead.');
		}

		return $this->getParent()->getFields()->get($keys[0]);
	}

	public function getCardinality(): RelationCardinality
	{
		return RelationCardinality::SINGLE;
	}

	public function isJunction(): bool
	{
		return false;
	}

	public function end(): Collection
	{
		return $this->requireCollectionParent(static::class);
	}

	public function generate(DefinitionBuildContext $context): void
	{
	}

	public function validate(DefinitionBuildContext $context): void
	{
		$parent = $this->requireCollectionParent(static::class);
		$keys = $this->rawInnerKeys();
		$inputs = $this instanceof RelationSchemaResolverInterface ? $this->getResolverFields() : [];
		if ($inputs !== [] && $keys === []) {
			throw new RelationException("Row-dependent relation '{$this->getName()}' requires an inner key.");
		}
		foreach ($inputs as $field) {
			if (! $parent->hasField($field)) {
				throw new RelationException("Relation '{$this->getName()}' references missing resolver field '{$parent->getName()}.{$field}'.");
			}
		}
		foreach ($keys as $innerKey) {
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
	}

	protected function validateKeyTypes(CollectionInterface $target, RelationKeyPairing $keys): void
	{
		$source = $this->requireCollectionParent(static::class);
		foreach ($keys->getPairs() as ['left' => $left, 'right' => $right]) {
			$sourceType = $source->getFields()->get($left)->getType();
			$targetType = $target->getFields()->get($right)->getType();
			if ($sourceType !== $targetType) {
				throw new InvalidArgumentException(
					"Relation {$source->getName()}.{$this->getName()} expects {$source->getName()}.{$left} ({$sourceType})"
					. " to match {$target->getName()}.{$right} ({$targetType}).",
				);
			}
		}
	}

	protected function requireCollectionParent(string $context): Collection
	{
		$owner = $this->owner();
		if (! $owner instanceof Collection) {
			throw new InvalidRelationParentException(
				sprintf("%s requires a collection parent, '%s' given.", $context, $owner::class)
			);
		}

		return $owner;
	}

	/**
	 * @return list<string>
	 */
	protected function rawInnerKeys(): array
	{
		/** @var list<string> $keys */
		$keys = $this->getArray('inner_keys');

		return $keys;
	}
}
