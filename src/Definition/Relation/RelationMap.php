<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ArrayIterator;
use IteratorAggregate;
use ON\Data\Definition\Collection\AbstractCollection;
use ON\Data\Definition\Exception\DefinitionNameConflictException;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Exception\SealedDefinitionException;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Support\DefinitionNode;
use Traversable;

/**
 * @implements IteratorAggregate<string, RelationInterface>
 */
final class RelationMap implements IteratorAggregate
{
	/**
	 * Hydrated relation instances or untouched pending relation payloads, keyed by relation name.
	 *
	 * @var array<string, RelationInterface|array<string, mixed>>
	 */
	private array $relations = [];

	public function __construct(
		private AbstractCollection $parent,
	) {
	}

	/**
	 * Create a map seeded with pending raw relation payloads for lazy restoration.
	 *
	 * @internal
	 *
	 * @param array<array-key, mixed> $items
	 */
	public static function fromPending(AbstractCollection $parent, array $items): self
	{
		$map = new self($parent);
		foreach ($items as $name => $entry) {
			if (! is_array($entry)) {
				throw new InvalidDefinitionDataException(sprintf('Stored relation "%s.%s" must be an array.', $parent->getName(), $name));
			}
			$map->relations[(string) $name] = $entry;
		}

		return $map;
	}

	/**
	 * Export all relations as plain-data arrays, preserving untouched pending payloads without hydrating them.
	 *
	 * @internal
	 *
	 * @return array<string, mixed>
	 */
	public function export(): array
	{
		$exported = [];

		foreach ($this->relations as $name => $entry) {
			$exported[$name] = $entry instanceof DefinitionNode ? $entry->exportDefinition() : $entry;
		}

		return $exported;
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

		$entry = $this->relations[$name];
		if (! is_array($entry)) {
			if ($entry instanceof DefinitionNode) {
				/** @var RelationInterface $entry */
				return $entry;
			}

			throw new RelationException("Undefined relation `{$name}`");
		}

		$relation = DefinitionFactory::restore($this->parent, $name, $entry, RelationInterface::class, 'relation');
		$this->relations[$name] = $relation;

		return $relation;
	}

	public function createOrReturn(string $name, string $class): RelationInterface
	{
		if ($this->parent->isSealed()) {
			throw new SealedDefinitionException(sprintf(
				"Cannot mutate sealed runtime collection '%s' relation map via createOrReturn(). Edit Definitions and call build() instead.",
				$this->parent->getName(),
			));
		}

		if ($this->parent->hasField($name)) {
			throw new DefinitionNameConflictException(
				sprintf(
					"Definition '%s' member name '%s' is already used by a field. Field and relation member names must be unique within a collection.",
					$this->parent->getName(),
					$name
				)
			);
		}

		if ($this->has($name)) {
			$relation = $this->get($name);
			if ($relation::class !== $class) {
				throw new InvalidDefinitionClassException(
					sprintf("Cannot redefine relation '%s' with class '%s'; stored class is '%s'.", $name, $class, $relation::class)
				);
			}

			return $relation;
		}

		$relation = DefinitionFactory::create($this->parent, $name, $class, RelationInterface::class, 'relation');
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
}
