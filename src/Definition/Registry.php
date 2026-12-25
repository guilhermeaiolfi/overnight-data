<?php

declare(strict_types=1);

namespace ON\Data\Definition;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\InvalidPrimaryKeyException;
use ON\Data\Definition\Internal\DefinitionEnvelope;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\Internal\MetadataPath;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Support\DefinitionNode;

/**
 * Sealed runtime registry of validated schema definitions.
 *
 * Obtain an instance from {@see Definitions::build()} (cold build) or
 * {@see Registry::fromArray()} (warm restore from canonical exported cache data).
 *
 * @phpstan-consistent-constructor
 */
class Registry implements CollectionLookupInterface
{
	public const string FORMAT_KIND = 'registry';

	public const int FORMAT_VERSION = 3;

	/** @var array<string, array<string, mixed>> */
	private array $rawCollections;

	/** @var array<string, ?CollectionInterface> */
	private array $collections;

	/** @var array<string, mixed> */
	private array $metadata;

	/** @var array<string, mixed> */
	private array $passthrough;

	/**
	 * @param array<string, array<string, mixed>> $collections
	 * @param array<string, mixed> $metadata
	 * @param array<string, mixed> $passthrough
	 */
	final protected function __construct(
		array $collections = [],
		array $metadata = [],
		array $passthrough = [],
	) {
		$this->rawCollections = $collections;
		$this->collections = $collections === []
			? []
			: array_fill_keys(array_keys($collections), null);
		$this->metadata = $metadata;
		$this->passthrough = $passthrough;
	}

	// Shallow cloning would leave materialized collections bound to the original registry.
	final protected function __clone()
	{
	}

	/**
	 * Warm-restore a sealed runtime registry from a canonical {@see toArray()} cache payload.
	 *
	 * Collections with composite keys and custom collection classes are checked on restore.
	 * Other collections restore on first access. Object identity is stable per registry instance.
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

		/** @var array<string, mixed> $metadata */
		$metadata = $parsed['metadata'] !== null && $parsed['metadata'] !== []
			? PlainData::sanitizeArray($parsed['metadata'], 'registry[metadata]')
			: [];

		$registry = new static($parsed['collections'], $metadata, $parsed['passthrough']);
		foreach ($parsed['collections'] as $name => $payload) {
			$values = $payload['values'] ?? null;
			$primaryKey = is_array($values) ? ($values['primaryKey'] ?? null) : null;
			// The built-in collection cannot have colliding key columns with fewer than two parts.
			if (($payload['class'] ?? null) === Collection::class && (! is_array($primaryKey) || count($primaryKey) < 2)) {
				continue;
			}

			$collection = $registry->resolveCollection($name);
			if ($collection === null || ! $collection->hasPrimaryKey() || ! $collection->isCompositePrimaryKey()) {
				continue;
			}

			$seenColumns = [];
			foreach ($collection->getPrimaryKeyColumns() as $column) {
				if (isset($seenColumns[$column])) {
					throw new InvalidPrimaryKeyException(sprintf(
						"Collection '%s' primary key maps more than one field to column '%s'.",
						$name,
						$column,
					));
				}

				$seenColumns[$column] = true;
			}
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
			if ($entry !== null) {
				if (! $entry instanceof DefinitionNode) {
					throw new InvalidDefinitionClassException(sprintf(
						'Collection "%s" (%s) must extend %s.',
						$name,
						$entry::class,
						DefinitionNode::class,
					));
				}

				$payload = $entry->exportDefinition();
			} else {
				$payload = $this->rawCollections[$name];
			}

			$collections[$name] = PlainData::sanitizeArray($payload, sprintf('registry[collections][%s]', $name));
		}

		$result = [
			'kind' => self::FORMAT_KIND,
			'version' => self::FORMAT_VERSION,
			'collections' => $collections,
		];

		if ($this->metadata !== []) {
			$result['metadata'] = PlainData::sanitizeArray($this->metadata, 'registry[metadata]');
		}

		foreach ($this->passthrough as $key => $value) {
			$result[$key] = PlainData::sanitize($value, sprintf('registry[%s]', $key));
		}

		return $result;
	}

	public function getCollection(string $name): ?CollectionInterface
	{
		$collection = $this->resolveCollection($name);

		return $collection?->isGenerated() ? null : $collection;
	}

	/** @internal Includes collections used only for relation execution. */
	public function resolveCollection(string $name): ?CollectionInterface
	{
		if (! array_key_exists($name, $this->collections)) {
			return null;
		}

		$cached = $this->collections[$name];
		if ($cached !== null) {
			return $cached;
		}

		/** @var CollectionInterface $collection */
		$collection = DefinitionFactory::restore(
			$this,
			$name,
			$this->rawCollections[$name],
			CollectionInterface::class,
			'collection',
		);
		$this->collections[$name] = $collection;
		unset($this->rawCollections[$name]);

		return $collection;
	}

	/**
	 * @return array<string, CollectionInterface>
	 */
	public function getCollections(): array
	{
		return array_filter($this->allCollections(), static fn (CollectionInterface $collection) => ! $collection->isGenerated());
	}

	/**
	 * @internal
	 * @return array<string, CollectionInterface>
	 */
	public function allCollections(): array
	{
		$collections = [];
		foreach (array_keys($this->collections) as $name) {
			$collection = $this->resolveCollection((string) $name);
			if ($collection !== null) {
				$collections[$name] = $collection;
			}
		}

		return $collections;
	}

	public function hasCollection(string $name): bool
	{
		if (! array_key_exists($name, $this->collections)) {
			return false;
		}

		return ! ($this->collections[$name]?->isGenerated() ?? $this->rawCollections[$name]['values']['generated'] ?? false);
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

	public function getMetadata(string $key, mixed $default = null): mixed
	{
		return MetadataPath::get($this->metadata, $key, $default);
	}

	public function hasMetadata(string $key): bool
	{
		return MetadataPath::has($this->metadata, $key);
	}
}
