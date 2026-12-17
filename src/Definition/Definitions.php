<?php

declare(strict_types=1);

namespace ON\Data\Definition;

use InvalidArgumentException;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Collection\MutableCollection;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\InvalidPrimaryKeyException;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Internal\DefinitionEnvelope;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\Relation\BuildableRelationInterface;

/**
 * Mutable authoring source for schema definitions.
 *
 * Fill collections in chunks across providers, edit them as needed, and call
 * {@see build()} to validate, run relation build steps, and produce an
 * independent structurally read-only runtime {@see Registry}.
 *
 * @phpstan-consistent-constructor
 */
class Definitions
{
	use MutableMetadataTrait;

	public const string FORMAT_KIND = 'definitions';

	public const int FORMAT_VERSION = 1;

	/**
	 * Hydrated mutable collections or untouched pending payloads, keyed by collection name.
	 *
	 * @var array<string, MutableCollection|array<string, mixed>>
	 */
	private array $collections = [];

	/**
	 * Untouched non-collection top-level sections preserved across array round-trips.
	 *
	 * @var array<string, mixed>
	 */
	private array $passthrough = [];

	public function __construct()
	{
	}

	/**
	 * Restore a mutable authoring source from a versioned {@see toArray()} payload.
	 *
	 * @param array<array-key, mixed> $data
	 */
	public static function fromArray(array $data): static
	{
		$definitions = new static();
		$definitions->restore($data, static::class . '::fromArray()');

		return $definitions;
	}

	/**
	 * Export a fresh, detached, versioned plain-data array with no PHP references.
	 *
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		$collections = [];
		foreach ($this->collections as $name => $entry) {
			if ($entry instanceof MutableCollection) {
				$entry = $entry->exportDefinition();
			}

			$collections[$name] = PlainData::sanitizeArray($entry, sprintf('definitions[collections][%s]', $name));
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
			$result[$key] = PlainData::sanitize($value, sprintf('definitions[%s]', $key));
		}

		return $result;
	}

	/**
	 * Create or resume a {@see MutableCollection}.
	 *
	 * @template T of MutableCollection
	 * @param class-string<T>|null $class
	 * @return ($class is null ? MutableCollection : T)
	 */
	public function collection(string $name, ?string $class = null): MutableCollection
	{
		if (trim($name) === '') {
			throw new InvalidArgumentException('Collection name cannot be empty.');
		}

		if (isset($this->collections[$name])) {
			$existing = $this->collections[$name];
			if ($existing instanceof MutableCollection) {
				if ($class !== null && $existing::class !== $class) {
					throw new InvalidArgumentException(
						sprintf("Cannot redefine collection with class '%s'; stored class is '%s'.", $class, $existing::class)
					);
				}

				/** @var T $existing */
				return $existing;
			}

			if (is_array($existing)) {
				$this->assertStoredClassMatches($existing, $class);

				/** @var T $restored */
				$restored = $this->getCollection($name)
					?? throw new InvalidArgumentException(sprintf("Collection '%s' is not defined.", $name));

				return $restored;
			}
		}

		$resolvedClass = $class ?? $this->defaultCollectionClass();
		if (is_a($resolvedClass, CollectionInterface::class, true) && ! is_a($resolvedClass, MutableCollection::class, true)) {
			throw new InvalidDefinitionClassException(sprintf(
				'Collection authoring class "%s" must extend %s. Use ->runtimeClass(%s::class) for a custom read-only runtime collection class.',
				$resolvedClass,
				MutableCollection::class,
				$resolvedClass,
			));
		}

		/** @var T $collection */
		$collection = DefinitionFactory::createAuthoring($this, $name, $resolvedClass, MutableCollection::class, 'collection');
		$collection->table($name);

		$defaultRuntimeClass = $this->defaultRuntimeCollectionClass();
		if ($defaultRuntimeClass !== null) {
			$collection->runtimeClass($defaultRuntimeClass);
		}

		$trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
		$collection->setFileDefinitionLocation($trace[1]['file'] ?? __FILE__);

		$this->collections[$name] = $collection;

		return $collection;
	}

	public function getCollection(string $name): ?MutableCollection
	{
		$entry = $this->collections[$name] ?? null;
		if ($entry instanceof MutableCollection) {
			return $entry;
		}

		if (! is_array($entry)) {
			return null;
		}

		$collection = DefinitionFactory::restoreAuthoring($this, $name, $entry, MutableCollection::class, 'collection');
		$this->collections[$name] = $collection;

		return $collection;
	}

	/**
	 * @return array<string, MutableCollection>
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

		return $entry instanceof MutableCollection || is_array($entry);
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

	/**
	 * Build an independent, validated, structurally read-only runtime {@see Registry}
	 * from a detached snapshot.
	 *
	 * Generated fields and build-time mutations exist only on the built registry;
	 * this source and any previously built registries remain isolated even if build fails.
	 */
	public function build(): Registry
	{
		$working = clone $this;
		$context = new DefinitionBuildContext($working);
		$working->beforeGenerate($context);
		$working->runRelationGeneration($context);
		$working->afterGenerate($context);
		$working->validateBuiltDefinitions($context);

		$runtimeCollections = [];
		foreach ($working->getCollections() as $name => $collection) {
			$runtimeCollections[$name] = PlainData::sanitizeArray(
				$collection->exportRuntimeDefinition(),
				sprintf('registry[collections][%s]', $name),
			);
		}

		$registryClass = $working->defaultRegistryClass();

		return $registryClass::fromArray([
			'kind' => Registry::FORMAT_KIND,
			'version' => Registry::FORMAT_VERSION,
			'collections' => $runtimeCollections,
			'metadata' => $working->exportMetadata(),
		] + $working->passthrough);
	}

	/**
	 * Minimal extension seam executed on the detached working graph before relation field generation.
	 */
	protected function beforeGenerate(DefinitionBuildContext $context): void
	{
	}

	/**
	 * Minimal extension seam executed on the detached working graph after relation field generation
	 * and before structural validation.
	 */
	protected function afterGenerate(DefinitionBuildContext $context): void
	{
	}

	/**
	 * @return class-string<MutableCollection>
	 */
	protected function defaultCollectionClass(): string
	{
		return MutableCollection::class;
	}

	/**
	 * Optional default read-only runtime {@see CollectionInterface} class applied to newly created collections.
	 *
	 * @return class-string<CollectionInterface>|null
	 */
	protected function defaultRuntimeCollectionClass(): ?string
	{
		return null;
	}

	/**
	 * @return class-string<Registry>
	 */
	protected function defaultRegistryClass(): string
	{
		return Registry::class;
	}

	/**
	 * Retain subclass configuration, but rebind all owned definitions to the working copy.
	 */
	final protected function __clone()
	{
		$this->restore($this->toArray(), static::class . '::build()');
	}

	/**
	 * @param array<array-key, mixed> $data
	 */
	private function restore(array $data, string $caller): void
	{
		$parsed = DefinitionEnvelope::parse($data, self::FORMAT_KIND, self::FORMAT_VERSION, $caller);
		$this->collections = $parsed['collections'];
		$this->hydrateMetadata($parsed);
		$this->passthrough = $parsed['passthrough'];
	}

	private function runRelationGeneration(DefinitionBuildContext $context): void
	{
		$relations = [];
		foreach ($context->getCollections() as $collection) {
			foreach ($collection->getRelations() as $relation) {
				if ($relation instanceof BuildableRelationInterface) {
					$relations[] = $relation;
				}
			}
		}

		// Each dependency can require a pass, even within one collection.
		// Allow one final pass to confirm that no more fields are generated.
		$maxPasses = count($relations) + 1;
		$previous = self::countFields($context);
		for ($pass = 0; $pass < $maxPasses; $pass++) {
			foreach ($relations as $relation) {
				$relation->prepareForBuild($context);
			}

			$current = self::countFields($context);
			if ($current === $previous) {
				return;
			}
			$previous = $current;
		}

		throw new RelationException('Relation field generation did not converge. Check custom prepareForBuild() implementations.');
	}

	private function validateBuiltDefinitions(DefinitionBuildContext $context): void
	{
		foreach ($context->getCollections() as $collection) {
			// Resolve stored field classes and state, including fields added by hooks.
			foreach ($collection->getFields()->getNames() as $fieldName) {
				$collection->getFields()->get((string) $fieldName);
			}

			if ($collection->hasPrimaryKey()) {
				foreach ($collection->getPrimaryKey() as $pkField) {
					if (! $collection->hasField($pkField)) {
						throw new InvalidPrimaryKeyException(sprintf(
							"Collection '%s' primary key references undefined field '%s'.",
							$collection->getName(),
							$pkField,
						));
					}
				}
			}

			foreach ($collection->getIndexes() as $index) {
				foreach ($index['fields'] as $indexField) {
					if (! $collection->hasField($indexField)) {
						throw new InvalidArgumentException(sprintf(
							"Collection '%s' index references undefined field '%s'.",
							$collection->getName(),
							$indexField,
						));
					}
				}
			}

			foreach ($collection->getRelations() as $relation) {
				if ($relation instanceof BuildableRelationInterface) {
					$relation->validateForBuild($context);
				}
			}
		}
	}

	private static function countFields(DefinitionBuildContext $context): int
	{
		$count = 0;
		foreach ($context->getCollections() as $collection) {
			$count += count($collection->getFields());
		}

		return $count;
	}

	/**
	 * @param array<string, mixed> $items
	 */
	private function assertStoredClassMatches(array $items, ?string $class): void
	{
		if ($class === null) {
			return;
		}

		$storedClass = DefinitionFactory::requireStoredAuthoringClass(
			$items,
			MutableCollection::class,
			'collection',
		);

		if ($storedClass !== $class) {
			throw new InvalidArgumentException(
				sprintf("Cannot redefine collection with class '%s'; stored class is '%s'.", $class, $storedClass)
			);
		}
	}
}
