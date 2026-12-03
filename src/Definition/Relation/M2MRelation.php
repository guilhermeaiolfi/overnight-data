<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use LogicException;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\DerivedCollectionProviderInterface;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\ORM\Relation\Persistence\ManyToManyPersistencePlanner;
use ON\Data\Query\Relation\Loader\M2MLoader;

class M2MRelation extends AbstractRelation implements DerivedCollectionProviderInterface
{
	public ?M2MThrough $through = null;

	protected static function definitionDefaults(): array
	{
		return array_replace(parent::definitionDefaults(), [
			'collection_factory' => '',
			'through' => null,
			'loader' => M2MLoader::class,
			'persistencePlanner' => ManyToManyPersistencePlanner::class,
		]);
	}

	public function getThrough(): M2MThrough
	{
		return $this->through ??= $this->restoreThrough()
			?? throw new LogicException(sprintf(
				'Relation "%s" is missing through metadata.',
				$this->getName(),
			));
	}

	public function getCardinality(): RelationCardinality
	{
		return RelationCardinality::MANY;
	}

	public function getDerivedCollectionName(): ?string
	{
		$name = $this->through?->getCollectionName();

		return $name === '' ? null : $name;
	}

	public function deriveCollection(): array
	{
		$through = $this->getThrough();
		$owner = $this->getParent();
		$target = $this->getRegistry()->getDeclaredCollection($this->getCollectionName());
		if ($target === null) {
			throw new RelationException(sprintf("Cannot derive through collection '%s' without target collection '%s'.", $through->getCollectionName(), $this->getCollectionName()));
		}

		$fields = [];
		$mappings = [];
		$endpointMappings = [[$owner, $this->getKeyPairing()->reverse()], [$target, $through->getKeyPairing()]];
		foreach ($endpointMappings as [$endpoint, $pairing]) {
			foreach ($pairing->getPairs() as ['left' => $pivotField, 'right' => $endpointField]) {
				$type = $endpoint->getFields()->get($endpointField)->getType();
				if (isset($fields[$pivotField]) && $fields[$pivotField]['type'] !== $type) {
					throw new RelationException(sprintf("Through collection '%s' has conflicting types for field '%s'.", $through->getCollectionName(), $pivotField));
				}

				$fields[$pivotField] = Field::createDefinition(['type' => $type]);
				$mappings[] = [$pivotField, $endpoint->getName(), $endpointField];
			}
		}
		ksort($fields, SORT_STRING);
		sort($mappings);

		return [
			'definition' => array_replace(Collection::defaultDefinition($through->getCollectionName()), [
				'fields' => $fields,
				'primaryKey' => array_map('strval', array_keys($fields)),
			]),
			'inputs' => $mappings,
		];
	}

	public function getKeyPairing(): RelationKeyPairing
	{
		return $this->keyPairing ??= RelationKeyPairing::from(
			$this->getInnerKeys(),
			$this->getThrough()->getInnerKeys(),
		);
	}

	public function isJunction(): bool
	{
		return true;
	}

	public function outerKey(string|array $fieldName): self
	{
		parent::outerKey($fieldName);
		$this->through?->resetKeyPairing();

		return $this;
	}

	public function through(string $collection): M2MThrough
	{
		if (! isset($this->items['through']) || ! is_array($this->items['through'])) {
			$this->items['through'] = [];
			$throughItems = &$this->items['through'];
			$this->through = DefinitionFactory::create(
				$this,
				'through',
				$throughItems,
				M2MThrough::class,
				M2MThrough::class,
				'through',
			);
		}

		$this->through ??= $this->restoreThrough();
		$this->through->collection($collection);

		return $this->through;
	}

	public function collectionFactory(string $factory): self
	{
		$this->set('collection_factory', $factory);

		return $this;
	}

	public function getCollectionFactory(): string
	{
		return (string) $this->get('collection_factory');
	}

	protected function initializeRuntimeState(): void
	{
		parent::initializeRuntimeState();
		$this->through = $this->restoreThrough();
	}

	private function restoreThrough(): ?M2MThrough
	{
		if (! isset($this->items['through']) || ! is_array($this->items['through'])) {
			return null;
		}

		$throughItems = &$this->items['through'];

		/** @var M2MThrough $through */
		$through = DefinitionFactory::restore(
			$this,
			'through',
			$throughItems,
			M2MThrough::class,
			'through',
		);

		return $through;
	}
}
