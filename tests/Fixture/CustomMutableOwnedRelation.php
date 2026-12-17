<?php

declare(strict_types=1);

namespace Tests\ON\Data\Fixture;

use LogicException;
use ON\Data\Definition\Collection\MutableCollection;
use ON\Data\Definition\MutableDefinitionInterface;
use ON\Data\Definition\MutableMetadataTrait;
use ON\Data\Definition\MutablePluginHostTrait;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlannerInterface;
use ON\Data\Query\Relation\Loader\LoaderInterface;

final class CustomMutableOwnedRelation extends CustomOwnedRelation implements MutableDefinitionInterface
{
	use MutableMetadataTrait;
	use MutablePluginHostTrait;

	public function collection(string $collectionName): self
	{
		$this->collectionName = $collectionName;

		return $this;
	}

	public function nullable(bool $nullable): self
	{
		$this->nullable = $nullable;

		return $this;
	}

	public function cascade(bool $cascade): self
	{
		$this->cascade = $cascade;

		return $this;
	}

	public function foreignKey(bool $create = true): self
	{
		$this->foreignKey = $create;

		return $this;
	}

	public function onDelete(ForeignKeyAction|string $action): self
	{
		$this->onDelete = $action instanceof ForeignKeyAction ? $action : ForeignKeyAction::fromString($action);

		return $this;
	}

	public function onUpdate(ForeignKeyAction|string $action): self
	{
		$this->onUpdate = $action instanceof ForeignKeyAction ? $action : ForeignKeyAction::fromString($action);

		return $this;
	}

	public function exclusive(bool $exclusive): self
	{
		$this->exclusive = $exclusive;

		return $this;
	}

	public function load(string $load): self
	{
		$this->load = $load;

		return $this;
	}

	/**
	 * @param string|list<string> $fieldName
	 */
	public function innerKey(string|array $fieldName): self
	{
		$this->innerKeys = is_array($fieldName) ? array_values($fieldName) : [$fieldName];

		return $this;
	}

	/**
	 * @param string|list<string> $fieldName
	 */
	public function outerKey(string|array $fieldName): self
	{
		$this->outerKeys = is_array($fieldName) ? array_values($fieldName) : [$fieldName];

		return $this;
	}

	public function loader(string $loader): self
	{
		if (! is_a($loader, LoaderInterface::class, true)) {
			throw new LogicException(sprintf('Relation "%s" loader must implement %s.', $this->getName(), LoaderInterface::class));
		}

		$this->loader = $loader;

		return $this;
	}

	public function persistencePlanner(string $planner): self
	{
		if (! is_a($planner, RelationPersistencePlannerInterface::class, true)) {
			throw new LogicException(sprintf('Relation "%s" persistence planner must implement %s.', $this->getName(), RelationPersistencePlannerInterface::class));
		}

		$this->persistencePlanner = $planner;

		return $this;
	}

	/**
	 * @param array<array-key, mixed> $where
	 */
	public function where(array $where): self
	{
		$this->where = self::sanitizePlainDataArray($where, 'custom_relation.where');

		return $this;
	}

	/**
	 * @param array<array-key, mixed> $orderBy
	 */
	public function orderBy(array $orderBy): self
	{
		$this->orderBy = self::sanitizePlainDataArray($orderBy, 'custom_relation.orderBy');

		return $this;
	}

	public function options(): CustomMutableRelationOptions
	{
		$existing = $this->getOptions();
		if ($existing instanceof CustomMutableRelationOptions) {
			return $existing;
		}

		$this->options = $this->createChild(
			'options',
			CustomMutableRelationOptions::class,
			CustomMutableRelationOptions::class,
			'relation options',
		);

		return $this->options;
	}

	public function end(): MutableCollection
	{
		$owner = $this->owner();

		return $owner instanceof MutableCollection
			? $owner
			: throw new LogicException("Relation '{$this->getName()}' cannot navigate with end() outside authoring.");
	}

	public function getRuntimeClass(): string
	{
		return CustomOwnedRelation::class;
	}
}
