<?php

declare(strict_types=1);

namespace ON\Data\Definition;

use InvalidArgumentException;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Support\DefinitionNode;

class Registry
{
	use MetadataTrait;

	/**
	 * Hydrated collections or untouched pending collection payloads, keyed by collection name.
	 *
	 * @var array<string, CollectionInterface|array<string, mixed>>
	 */
	private array $collections = [];

	/**
	 * Untouched non-collection top-level sections preserved across array round-trips (for example legacy views).
	 *
	 * @var array<string, mixed>
	 */
	private array $passthrough = [];

	/**
	 * @param array<string, mixed>|null $items
	 */
	public function __construct(?array $items = null)
	{
		if ($items === null) {
			return;
		}

		if (! array_key_exists('collections', $items) || ! is_array($items['collections'])) {
			throw new InvalidArgumentException('Registry collections must be an array.');
		}

		foreach ($items['collections'] as $name => $definition) {
			if (! is_array($definition)) {
				throw new InvalidDefinitionDataException(sprintf('Stored collection "%s" must be an array.', $name));
			}
			$this->collections[(string) $name] = $definition;
		}

		if (array_key_exists('metadata', $items) && is_array($items['metadata'])) {
			$this->hydrateMetadata($items);
		}

		foreach ($items as $key => $value) {
			if ($key === 'collections' || $key === 'metadata') {
				continue;
			}

			$this->passthrough[(string) $key] = $value;
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public function all(): array
	{
		$collections = [];
		foreach ($this->collections as $name => $entry) {
			if ($entry instanceof CollectionInterface) {
				if (! $entry instanceof DefinitionNode) {
					throw new InvalidDefinitionClassException(sprintf(
						'Collection "%s" (%s) must extend %s.',
						$name,
						$entry::class,
						DefinitionNode::class,
					));
				}

				$entry = $entry->exportDefinition();
			}

			$collections[$name] = PlainData::sanitizeArray($entry, sprintf('root[collections][%s]', $name));
		}

		$result = ['collections' => $collections];

		if ($this->hasMetadata()) {
			$result['metadata'] = $this->exportMetadata();
		}

		foreach ($this->passthrough as $key => $value) {
			$result[$key] = PlainData::sanitize($value, sprintf('root[%s]', $key));
		}

		return $result;
	}

	public function collection(string $name, ?string $class = null): CollectionInterface
	{
		if (trim($name) === '') {
			throw new InvalidArgumentException('Collection name cannot be empty.');
		}

		if (isset($this->collections[$name])) {
			$existing = $this->collections[$name];
			if ($existing instanceof CollectionInterface) {
				if ($class !== null && $existing::class !== $class) {
					throw new InvalidArgumentException(
						sprintf("Cannot redefine collection with class '%s'; stored class is '%s'.", $class, $existing::class)
					);
				}

				return $existing;
			}

			if (is_array($existing)) {
				$this->assertStoredClassMatches($existing, $class);

				return $this->getCollection($name) ?? throw new InvalidArgumentException(sprintf("Collection '%s' is not defined.", $name));
			}
		}

		$class ??= $this->defaultCollectionClass();
		$collection = DefinitionFactory::create($this, $name, $class, CollectionInterface::class, 'collection');
		$collection->table($name);

		$trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
		$collection->setFileDefinitionLocation($trace[1]['file'] ?? __FILE__);

		$this->collections[$name] = $collection;

		return $collection;
	}

	public function getCollection(string $name): ?CollectionInterface
	{
		$entry = $this->collections[$name] ?? null;
		if ($entry instanceof CollectionInterface) {
			return $entry;
		}

		if (! is_array($entry)) {
			return null;
		}

		$collection = DefinitionFactory::restore($this, $name, $entry, CollectionInterface::class, 'collection');
		$this->collections[$name] = $collection;

		return $collection;
	}

	/**
	 * @return array<string, CollectionInterface>
	 */
	public function getCollections(): array
	{
		$collections = [];
		foreach (array_keys($this->collections) as $name) {
			$collection = $this->getCollection((string) $name);
			if ($collection !== null) {
				$collections[$name] = $collection;
			}
		}

		return $collections;
	}

	public function hasCollection(string $name): bool
	{
		$entry = $this->collections[$name] ?? null;

		return $entry instanceof CollectionInterface || is_array($entry);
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
		foreach ($this->getCollections() as $collection) {
			$file = $collection->getFileDefinitionLocation();
			if (! is_string($file)) {
				continue;
			}

			$files[$file] ??= [];
			$files[$file][] = $collection->getName();
		}

		return $files;
	}

	/**
	 * @return class-string<CollectionInterface>
	 */
	protected function defaultCollectionClass(): string
	{
		return Collection::class;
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
}
