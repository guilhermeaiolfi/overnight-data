<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ArrayIterator;
use IteratorAggregate;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\Registry;
use ON\Data\Support\DefinitionNode;
use Traversable;

/**
 * Structurally read-only map of collection relations with lazy runtime restoration.
 *
 * @implements IteratorAggregate<string, RelationInterface>
 */
class RelationMap implements IteratorAggregate
{
	/**
	 * Hydrated relation instances or untouched pending relation payloads, keyed by relation name.
	 *
	 * @var array<string, RelationInterface|array<string, mixed>>
	 */
	protected array $relations = [];

	/**
	 * @param array<array-key, mixed> $items
	 */
	public function __construct(
		protected readonly Collection $parent,
		array $items = [],
	) {
		foreach ($items as $name => $entry) {
			if (! is_array($entry)) {
				throw new InvalidDefinitionDataException(sprintf('Stored relation "%s.%s" must be an array.', $this->parent->getName(), $name));
			}
			$this->relations[(string) $name] = $entry;
		}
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

	/**
	 * Export all relations as read-only runtime plain-data arrays for {@see Registry} hydration.
	 *
	 * @internal
	 *
	 * @return array<string, mixed>
	 */
	public function exportRuntime(): array
	{
		$exported = [];

		foreach (array_keys($this->relations) as $name) {
			$relation = $this->get((string) $name);
			if ($relation instanceof DefinitionNode) {
				$exported[$name] = $relation->exportRuntimeDefinition();
			}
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

		$relation = $this->restoreRelation($name, $entry);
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
	 * @param array<string, mixed> $entry
	 */
	protected function restoreRelation(string $name, array $entry): RelationInterface
	{
		return DefinitionFactory::restoreRuntime($this->parent, $name, $entry, RelationInterface::class, 'relation');
	}
}
