<?php

declare(strict_types=1);

namespace ON\Data\Definition;

use InvalidArgumentException;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Collection\DerivedCollectionProviderInterface;
use ON\Data\Definition\Exception\DefinitionNameConflictException;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Support\Dot;

final class Registry extends Dot
{
	/** @var array<string, CollectionInterface> */
	private array $collections = [];

	/** @var array<string, array{data: array{definition: array<string, mixed>, inputs: list<mixed>}, collection: CollectionInterface}> */
	private array $derivedCollections = [];

	/**
	 * @param array<string, mixed>|null $items
	 */
	public function __construct(?array $items = null)
	{
		parent::__construct($items ?? ['collections' => []]);
		if (! is_array($this->items['collections'] ?? null)) {
			throw new InvalidArgumentException('Registry collections must be an array.');
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public function all(): array
	{
		$items = parent::all();
		self::assertPlainData($items);

		return $items;
	}

	public function collection(string $name, ?string $class = null): CollectionInterface
	{
		if (trim($name) === '') {
			throw new InvalidArgumentException('Collection name cannot be empty.');
		}

		if (isset($this->items['collections'][$name]) && is_array($this->items['collections'][$name])) {
			$this->assertStoredClassMatches($this->items['collections'][$name], $class);

			return $this->getDeclaredCollection($name) ?? throw new InvalidArgumentException(sprintf("Collection '%s' is not defined.", $name));
		}

		unset($this->derivedCollections[$name]);
		$class ??= Collection::class;
		$this->items['collections'][$name] = [];
		$slot = &$this->items['collections'][$name];
		$this->collections[$name] = DefinitionFactory::create($this, $name, $slot, $class, CollectionInterface::class, 'collection', [
			'table' => $name,
		]);

		$trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
		$this->collections[$name]->setFileDefinitionLocation($trace[1]['file'] ?? __FILE__);

		return $this->collections[$name];
	}

	public function getCollection(string $name): ?CollectionInterface
	{
		$declared = $this->getDeclaredCollection($name);
		if ($declared !== null) {
			return $declared;
		}

		$definitions = $this->getDerivedCollectionDefinitions($name);
		if (! isset($definitions[$name])) {
			unset($this->derivedCollections[$name]);

			return null;
		}

		return $this->resolveDerivedCollection($name, $definitions[$name]);
	}

	/** @internal Access explicit definitions when deriving additional collections. */
	public function getDeclaredCollection(string $name): ?CollectionInterface
	{
		if (isset($this->collections[$name])) {
			return $this->collections[$name];
		}

		if (! isset($this->items['collections'][$name]) || ! is_array($this->items['collections'][$name])) {
			return null;
		}

		$items = &$this->items['collections'][$name];
		$this->collections[$name] = DefinitionFactory::restore($this, $name, $items, CollectionInterface::class, 'collection');

		return $this->collections[$name];
	}

	/**
	 * @return array<string, CollectionInterface>
	 */
	public function getCollections(): array
	{
		$collections = iterator_to_array($this->getDeclaredCollections());
		$definitions = $this->getDerivedCollectionDefinitions();
		$this->derivedCollections = array_intersect_key($this->derivedCollections, $definitions);
		foreach ($definitions as $name => $definition) {
			$collections[$name] = $this->resolveDerivedCollection((string) $name, $definition);
		}

		return $collections;
	}

	public function hasCollection(string $name): bool
	{
		return (isset($this->items['collections'][$name]) && is_array($this->items['collections'][$name]))
			|| $this->getCollection($name) !== null;
	}

	public function getDefinition(string $name): ?DefinitionInterface
	{
		return $this->getCollection($name);
	}

	public function hasDefinition(string $name): bool
	{
		return $this->hasCollection($name);
	}

	public function getDefinitionFiles(): array
	{
		$files = [];
		foreach ($this->getDeclaredCollections() as $collection) {
			$file = $collection->getFileDefinitionLocation();
			if (! is_string($file)) {
				continue;
			}

			$files[$file] ??= [];
			$files[$file][] = $collection->getName();
		}

		return $files;
	}

	/** @return iterable<string, CollectionInterface> */
	private function getDeclaredCollections(): iterable
	{
		foreach (array_keys($this->items['collections']) as $name) {
			$collection = $this->getDeclaredCollection((string) $name);
			if ($collection !== null) {
				yield $collection->getName() => $collection;
			}
		}
	}

	/** @return iterable<DerivedCollectionProviderInterface> */
	private function getDerivedCollectionProviders(): iterable
	{
		foreach ($this->items['collections'] as $collectionName => $collection) {
			$relations = is_array($collection) ? ($collection['relations'] ?? null) : null;
			if (! is_array($relations)) {
				continue;
			}

			foreach ($relations as $relationName => $relation) {
				$class = is_array($relation) ? ($relation['class'] ?? null) : null;
				if (is_string($class) && is_a($class, DerivedCollectionProviderInterface::class, true)) {
					$provider = $this->getDeclaredCollection((string) $collectionName)?->getRelation((string) $relationName);
					if ($provider instanceof DerivedCollectionProviderInterface) {
						yield $provider;
					}
				}
			}
		}
	}

	/** @return array<string, array{definition: array<string, mixed>, inputs: list<mixed>}> */
	private function getDerivedCollectionDefinitions(?string $onlyName = null): array
	{
		$definitions = [];
		foreach ($this->getDerivedCollectionProviders() as $provider) {
			$name = $provider->getDerivedCollectionName();
			if ($name === null || ($onlyName !== null && $name !== $onlyName) || isset($this->items['collections'][$name])) {
				continue;
			}

			$definition = $provider->deriveCollection();
			if (isset($definitions[$name]) && $definitions[$name] !== $definition) {
				throw new DefinitionNameConflictException(sprintf("Derived collection '%s' has conflicting definitions.", $name));
			}

			$definitions[$name] = $definition;
		}

		return $definitions;
	}

	/** @param array{definition: array<string, mixed>, inputs: list<mixed>} $derived */
	private function resolveDerivedCollection(string $name, array $derived): CollectionInterface
	{
		$cached = $this->derivedCollections[$name] ?? null;
		if ($cached !== null && $cached['data'] === $derived) {
			return $cached['collection'];
		}

		$slot = $derived['definition'];
		$collection = DefinitionFactory::restore($this, $name, $slot, CollectionInterface::class, 'collection');
		$this->derivedCollections[$name] = ['data' => $derived, 'collection' => $collection];

		return $collection;
	}

	/**
	 * @param array<string, mixed> $items
	 */
	private function assertStoredClassMatches(array $items, ?string $class): void
	{
		if ($class === null) {
			return;
		}

		$storedClass = DefinitionFactory::requireStoredClass(
			$items,
			CollectionInterface::class,
			'collection'
		);

		if ($storedClass !== $class) {
			throw new InvalidArgumentException(
				sprintf("Cannot redefine collection with class '%s'; stored class is '%s'.", $class, $storedClass)
			);
		}
	}

	private static function assertPlainData(mixed $value, string $path = 'root'): void
	{
		if (is_array($value)) {
			foreach ($value as $key => $nestedValue) {
				self::assertPlainData($nestedValue, sprintf('%s[%s]', $path, (string) $key));
			}

			return;
		}

		if (is_object($value)) {
			throw new InvalidDefinitionDataException(sprintf('Definition export contains object data at %s.', $path));
		}

		if (is_resource($value)) {
			throw new InvalidDefinitionDataException(sprintf('Definition export contains resource data at %s.', $path));
		}

		if (! is_string($value) && ! is_int($value) && ! is_float($value) && ! is_bool($value) && $value !== null) {
			throw new InvalidDefinitionDataException(sprintf('Definition export contains unsupported data at %s.', $path));
		}
	}
}
