<?php

declare(strict_types=1);

namespace ON\Data\Definition;

use InvalidArgumentException;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Collection\CollectionDraft;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\InvalidPrimaryKeyException;
use ON\Data\Definition\Internal\DefinitionEnvelope;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\Relation\BuildableRelationInterface;

/**
 * Mutable authoring source for schema definitions.
 *
 * Fill collections in chunks across providers, edit them as needed, and call
 * {@see build()} to validate, run relation build steps, and produce an
 * independent sealed runtime {@see Registry}.
 *
 * @phpstan-consistent-constructor
 */
class Definitions
{
	use MetadataTrait;

	public const string FORMAT_KIND = 'definitions';

	public const int FORMAT_VERSION = 1;

	/**
	 * Hydrated collection drafts or untouched pending payloads, keyed by collection name.
	 *
	 * @var array<string, CollectionDraft|array<string, mixed>>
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
		$parsed = DefinitionEnvelope::parse(
			$data,
			self::FORMAT_KIND,
			self::FORMAT_VERSION,
			static::class . '::fromArray()',
		);

		$definitions = new static();
		$definitions->collections = $parsed['collections'];
		if ($parsed['metadata'] !== null) {
			$definitions->hydrateMetadata(['metadata' => $parsed['metadata']]);
		}
		$definitions->passthrough = $parsed['passthrough'];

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
			if ($entry instanceof CollectionDraft) {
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
	 * Create or resume a mutable {@see CollectionDraft}.
	 *
	 * @template T of CollectionDraft
	 * @param class-string<T>|null $class
	 * @return ($class is null ? CollectionDraft : T)
	 */
	public function collection(string $name, ?string $class = null): CollectionDraft
	{
		if (trim($name) === '') {
			throw new InvalidArgumentException('Collection name cannot be empty.');
		}

		if (isset($this->collections[$name])) {
			$existing = $this->collections[$name];
			if ($existing instanceof CollectionDraft) {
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
		if (is_a($resolvedClass, CollectionInterface::class, true)) {
			throw new InvalidDefinitionClassException(sprintf(
				'Collection draft class "%s" must extend %s and cannot implement %s. Use ->runtimeClass(%s::class) for a custom runtime collection class.',
				$resolvedClass,
				CollectionDraft::class,
				CollectionInterface::class,
				$resolvedClass,
			));
		}

		/** @var T $collection */
		$collection = DefinitionFactory::create($this, $name, $resolvedClass, CollectionDraft::class, 'collection draft');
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

	public function getCollection(string $name): ?CollectionDraft
	{
		$entry = $this->collections[$name] ?? null;
		if ($entry instanceof CollectionDraft) {
			return $entry;
		}

		if (! is_array($entry)) {
			return null;
		}

		$collection = DefinitionFactory::restore($this, $name, $entry, CollectionDraft::class, 'collection draft');
		$this->collections[$name] = $collection;

		return $collection;
	}

	/**
	 * @return array<string, CollectionDraft>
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

		return $entry instanceof CollectionDraft || is_array($entry);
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
	 * Build an independent, validated, sealed runtime {@see Registry} from a detached snapshot.
	 *
	 * Generated fields and build-time mutations exist only on the built registry;
	 * this source and any previously built registries remain isolated even if build fails.
	 */
	public function build(): Registry
	{
		$working = $this->detachedWorkingCopy();

		foreach ($working->getCollections() as $collection) {
			foreach ($collection->getFields() as $field) {
				// Materialize and validate every field class discriminator.
			}
			foreach ($collection->getRelations() as $relation) {
				// Materialize and validate every relation class discriminator.
			}
		}

		$context = new DefinitionBuildContext($working);

		$this->beforeGenerate($context);
		$this->runRelationGeneration($context);
		$this->afterGenerate($context);
		$this->validateBuiltDefinitions($context);

		$runtimeCollections = [];
		foreach ($working->getCollections() as $name => $draft) {
			$runtimeCollections[$name] = PlainData::sanitizeArray(
				$draft->exportRuntimeDefinition(),
				sprintf('registry[collections][%s]', $name),
			);
		}

		$metadata = $working->hasMetadata() ? $working->exportMetadata() : [];
		$passthrough = [];
		foreach ($working->passthrough as $key => $value) {
			$passthrough[$key] = PlainData::sanitize($value, sprintf('registry[%s]', $key));
		}

		$registryClass = $this->defaultRegistryClass();

		return $registryClass::fromBuilt($runtimeCollections, $metadata, $passthrough);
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
	 * @return class-string<CollectionDraft>
	 */
	protected function defaultCollectionClass(): string
	{
		return CollectionDraft::class;
	}

	/**
	 * Optional default runtime {@see CollectionInterface} class applied to newly created drafts.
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

	private function detachedWorkingCopy(): static
	{
		$parsed = DefinitionEnvelope::parse(
			$this->toArray(),
			self::FORMAT_KIND,
			self::FORMAT_VERSION,
			static::class . '::build()',
		);

		$working = clone $this;
		$working->collections = $parsed['collections'];
		$working->metadataMap = null;
		if ($parsed['metadata'] !== null) {
			$working->hydrateMetadata(['metadata' => $parsed['metadata']]);
		}
		$working->passthrough = $parsed['passthrough'];

		return $working;
	}

	private function runRelationGeneration(DefinitionBuildContext $context): void
	{
		$maxPasses = max(1, count($context->getCollections()) + 1);

		for ($pass = 0; $pass < $maxPasses; $pass++) {
			$beforeCount = self::countFields($context);

			foreach ($context->getCollections() as $collection) {
				foreach ($collection->getRelations() as $relation) {
					if ($relation instanceof BuildableRelationInterface) {
						$relation->prepareForBuild($context);
					}
				}
			}

			if (self::countFields($context) === $beforeCount) {
				break;
			}
		}
	}

	private function validateBuiltDefinitions(DefinitionBuildContext $context): void
	{
		foreach ($context->getCollections() as $collection) {
			DefinitionFactory::assertClass($collection->getRuntimeClass(), CollectionInterface::class, 'collection');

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

		$storedClass = DefinitionFactory::requireStoredClass(
			$items,
			CollectionDraft::class,
			'collection draft',
		);

		if ($storedClass !== $class) {
			throw new InvalidArgumentException(
				sprintf("Cannot redefine collection with class '%s'; stored class is '%s'.", $class, $storedClass)
			);
		}
	}
}
