<?php

declare(strict_types=1);

namespace ON\Data\Definition;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Internal\DefinitionEnvelope;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Support\DefinitionNode;

/**
 * Sealed runtime registry of validated schema definitions.
 *
 * Obtain a runtime registry via {@see Definitions::build()} (cold build) or
 * {@see Registry::fromArray()} (warm cache restore).
 *
 * @phpstan-consistent-constructor
 */
class Registry
{
	use MetadataTrait;

	public const string FORMAT_KIND = 'registry';

	public const int FORMAT_VERSION = 1;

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

	final protected function __construct()
	{
	}

	/**
	 * Warm-restore a sealed runtime registry from a versioned {@see toArray()} cache payload.
	 *
	 * Collections, fields, relations, plugins, and widgets restore lazily on access with
	 * stable object identity per registry instance.
	 *
	 * @param array<array-key, mixed> $data
	 */
	public static function fromArray(array $data): static
	{
		$parsed = DefinitionEnvelope::parse(
			$data,
			self::FORMAT_KIND,
			self::FORMAT_VERSION,
			static::class . '::fromArray()',
		);

		$registry = new static();
		$registry->collections = $parsed['collections'];
		if ($parsed['metadata'] !== null) {
			$registry->hydrateMetadata(['metadata' => $parsed['metadata']]);
		}
		$registry->passthrough = $parsed['passthrough'];

		return $registry;
	}

	/**
	 * Construct a sealed runtime registry from already-validated built payloads.
	 *
	 * @internal Called by {@see Definitions::build()}.
	 *
	 * @param array<string, array<string, mixed>> $collections
	 * @param array<string, mixed> $metadata
	 * @param array<string, mixed> $passthrough
	 */
	final public static function fromBuilt(array $collections, array $metadata = [], array $passthrough = []): static
	{
		$registry = new static();
		if ($metadata !== []) {
			$registry->hydrateMetadata(['metadata' => $metadata]);
		}
		$registry->passthrough = $passthrough;

		foreach ($collections as $name => $payload) {
			$registry->collections[$name] = DefinitionFactory::restore(
				$registry,
				$name,
				$payload,
				CollectionInterface::class,
				'collection',
			);
		}

		return $registry;
	}

	/**
	 * Export a fresh, detached, versioned plain-data cache array with no PHP references.
	 *
	 * @return array<string, mixed>
	 */
	public function toArray(): array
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

			$collections[$name] = PlainData::sanitizeArray($entry, sprintf('registry[collections][%s]', $name));
		}

		$result = [
			'kind' => self::FORMAT_KIND,
			'version' => self::FORMAT_VERSION,
			'collections' => $collections,
		];

		if ($this->hasMetadata()) {
			$result['metadata'] = $this->exportMetadata();
		}

		foreach ($this->passthrough as $key => $value) {
			$result[$key] = PlainData::sanitize($value, sprintf('registry[%s]', $key));
		}

		return $result;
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

	/**
	 * @return array<string, list<string>>
	 */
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

	protected function isMetadataSealed(): bool
	{
		return true;
	}
}
