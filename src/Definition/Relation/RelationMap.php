<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ArrayIterator;
use InvalidArgumentException;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\DefinitionNode;
use ON\Data\Definition\Exception\DefinitionNameConflictException;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Exception\SealedDefinitionException;
use ON\Data\Definition\Internal\DefinitionFactory;
use Traversable;

final class RelationMap implements RelationMapInterface
{
	/** @var array<string, array<string, mixed>> */
	private array $raw = [];

	/** @var array<string, ?RelationInterface> */
	private array $relations = [];

	/**
	 * @param array<array-key, mixed> $rawRelations
	 */
	public function __construct(
		private readonly DefinitionInterface $parent,
		array $rawRelations = [],
	) {
		foreach ($rawRelations as $name => $entry) {
			if (! is_string($name) || $name === '' || ! is_array($entry)) {
				throw new InvalidDefinitionDataException(sprintf(
					"Stored relation '%s' on '%s' must be an array.",
					(string) $name,
					$parent->getName(),
				));
			}

			/** @var array<string, mixed> $entry */
			$this->raw[$name] = $entry;
			$this->relations[$name] = null;
		}
	}

	public function count(): int
	{
		return count($this->relations);
	}

	/**
	 * @return list<string>
	 */
	public function getNames(): array
	{
		return array_keys($this->relations);
	}

	public function has(string $name): bool
	{
		return array_key_exists($name, $this->relations);
	}

	public function get(string $name): RelationInterface
	{
		if (! array_key_exists($name, $this->relations)) {
			throw new RelationException("Undefined relation `{$name}`");
		}

		$cached = $this->relations[$name];
		if ($cached !== null) {
			return $cached;
		}

		/** @var RelationInterface $relation */
		$relation = DefinitionFactory::restore(
			$this->ownerNode(),
			$name,
			$this->raw[$name],
			RelationInterface::class,
			'relation',
		);
		$this->relations[$name] = $relation;
		unset($this->raw[$name]);

		return $relation;
	}

	/**
	 * @internal
	 */
	public function createOrReturn(string $name, ?string $explicitClass = null, string $defaultClass = HasOneRelation::class): RelationInterface
	{
		if ($this->parent->isBuilt()) {
			throw new SealedDefinitionException(sprintf(
				"Cannot modify sealed definition '%s' (%s) after building.",
				$this->parent->getName(),
				$this->parent::class,
			));
		}

		if (trim($name) === '') {
			throw new InvalidArgumentException('Relation name cannot be empty.');
		}

		if ($this->parent->hasField($name)) {
			throw new DefinitionNameConflictException(
				sprintf(
					"Definition '%s' member name '%s' is already used by a field. Field and relation member names must be unique within a collection.",
					$this->parent->getName(),
					$name,
				)
			);
		}

		if (array_key_exists($name, $this->relations)) {
			$relation = $this->get($name);
			if ($explicitClass !== null && $relation::class !== $explicitClass) {
				throw new InvalidDefinitionClassException(
					sprintf("Cannot redefine relation '%s' with class '%s'; stored class is '%s'.", $name, $explicitClass, $relation::class)
				);
			}

			return $relation;
		}

		$class = $explicitClass ?? $defaultClass;

		/** @var RelationInterface $relation */
		$relation = DefinitionFactory::create($this->ownerNode(), $name, $class, RelationInterface::class, 'relation');
		$this->relations[$name] = $relation;

		return $relation;
	}

	/**
	 * @return Traversable<string, RelationInterface>
	 */
	public function getIterator(): Traversable
	{
		$relations = [];
		foreach (array_keys($this->relations) as $name) {
			$relations[$name] = $this->get((string) $name);
		}

		return new ArrayIterator($relations);
	}

	/**
	 * @internal
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function exportAll(): array
	{
		$exported = [];
		foreach ($this->relations as $name => $relation) {
			if ($relation === null) {
				$exported[$name] = $this->raw[$name];

				continue;
			}

			if (! $relation instanceof DefinitionNode) {
				throw new InvalidDefinitionClassException(sprintf(
					"Relation '%s' (%s) must extend %s.",
					$name,
					$relation::class,
					DefinitionNode::class,
				));
			}

			$exported[$name] = $relation->exportDefinition();
		}

		return $exported;
	}

	private function ownerNode(): DefinitionNode
	{
		if (! $this->parent instanceof DefinitionNode) {
			throw new InvalidDefinitionClassException(sprintf(
				"Parent '%s' (%s) must extend %s.",
				$this->parent->getName(),
				$this->parent::class,
				DefinitionNode::class,
			));
		}

		return $this->parent;
	}
}
