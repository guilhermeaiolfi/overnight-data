<?php

declare(strict_types=1);

namespace ON\Data\Definition;

use InvalidArgumentException;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Build\OperationDefinitionCompiler;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Exception\InvalidPrimaryKeyException;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Internal\DefinitionEnvelope;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\Internal\MetadataPath;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\Relation\BuildableRelationInterface;
use ON\Data\Support\ServiceResolverInterface;
use ReflectionClass;

/**
 * Mutable authoring source for schema definitions.
 *
 * Configure collections, build an independent sealed {@see Registry} via {@see build()},
 * and optionally export/restore source declarations via {@see toArray()} and {@see fromArray()}.
 *
 * @phpstan-consistent-constructor
 */
class Definitions implements CollectionLookupInterface
{
	public const string FORMAT_KIND = 'definitions';

	public const int FORMAT_VERSION = 1;

	/** @var array<string, array<string, mixed>> */
	private array $rawCollections = [];

	/** @var array<string, ?Collection> */
	private array $collections = [];

	/** @var array<string, mixed> */
	private array $metadata = [];

	/** @var array<string, mixed> */
	private array $values = [];

	/** @var array<string, mixed> */
	private array $passthrough = [];

	public function __construct()
	{
	}

	/**
	 * Retain subclass state while rebinding all owned definitions onto a detached working copy.
	 */
	final protected function __clone()
	{
		$this->restore($this->toArray(), static::class . '::build()', sanitize: false);
	}

	/**
	 * Restore editable authoring definitions from a versioned {@see toArray()} payload.
	 *
	 * Incoming arrays are validated and detached from PHP references on import.
	 *
	 * @param array<array-key, mixed> $data
	 */
	public static function fromArray(array $data): static
	{
		$definitions = new static();
		$definitions->restore($data, static::class . '::fromArray()', sanitize: true);

		return $definitions;
	}

	/**
	 * Export a fresh, detached, versioned plain-data source snapshot with no PHP references.
	 *
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		$collections = [];
		foreach ($this->collections as $name => $entry) {
			$payload = $entry !== null
				? $entry->exportDefinition()
				: $this->rawCollections[$name];
			$collections[$name] = PlainData::sanitizeArray($payload, sprintf('definitions[collections][%s]', $name));
		}

		$result = [
			'kind' => self::FORMAT_KIND,
			'version' => self::FORMAT_VERSION,
			'collections' => $collections,
		];

		if ($this->metadata !== []) {
			$result['metadata'] = PlainData::sanitizeArray($this->metadata, 'definitions[metadata]');
		}

		if ($this->values !== []) {
			$result['values'] = PlainData::sanitizeArray($this->values, 'definitions[values]');
		}

		foreach ($this->passthrough as $key => $value) {
			$result[$key] = PlainData::sanitize($value, sprintf('definitions[%s]', $key));
		}

		return $result;
	}

	/**
	 * Create or resume a {@see Collection} for authoring.
	 *
	 * @template T of Collection
	 * @param class-string<T>|null $class
	 * @return ($class is null ? Collection : T)
	 */
	public function collection(string $name, ?string $class = null): Collection
	{
		if (trim($name) === '') {
			throw new InvalidArgumentException('Collection name cannot be empty.');
		}

		if (array_key_exists($name, $this->collections)) {
			$existing = $this->collections[$name];
			if ($existing !== null) {
				if ($class !== null && $existing::class !== $class) {
					throw new InvalidArgumentException(
						sprintf("Cannot redefine collection with class '%s'; stored class is '%s'.", $class, $existing::class)
					);
				}

				/** @var T $existing */
				return $existing;
			}

			if ($class !== null) {
				$storedClass = DefinitionFactory::requireStoredClass(
					$this->rawCollections[$name],
					Collection::class,
					'collection',
				);
				if ($storedClass !== $class) {
					throw new InvalidArgumentException(
						sprintf("Cannot redefine collection with class '%s'; stored class is '%s'.", $class, $storedClass)
					);
				}
			}

			/** @var T $restored */
			$restored = $this->getCollection($name)
				?? throw new InvalidArgumentException(sprintf("Collection '%s' is not defined.", $name));

			return $restored;
		}

		$resolvedClass = $class ?? $this->defaultCollectionClass();
		if (! is_a($resolvedClass, Collection::class, true)) {
			throw new InvalidDefinitionClassException(sprintf(
				'Invalid collection class "%s"; expected subclass of %s.',
				$resolvedClass,
				Collection::class,
			));
		}

		/** @var T $collection */
		$collection = DefinitionFactory::create($this, $name, $resolvedClass, Collection::class, 'collection');

		$trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
		$collection->setFileDefinitionLocation($trace[1]['file'] ?? __FILE__);

		$this->collections[$name] = $collection;

		return $collection;
	}

	public function getCollection(string $name): ?Collection
	{
		if (! array_key_exists($name, $this->collections)) {
			return null;
		}

		$cached = $this->collections[$name];
		if ($cached !== null) {
			return $cached;
		}

		/** @var Collection $collection */
		$collection = DefinitionFactory::restore(
			$this,
			$name,
			$this->rawCollections[$name],
			Collection::class,
			'collection',
		);
		$this->collections[$name] = $collection;
		unset($this->rawCollections[$name]);

		return $collection;
	}

	/**
	 * @return array<string, Collection>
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
		return array_key_exists($name, $this->collections);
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

	public function metadata(string $key, mixed $value): static
	{
		$sanitized = PlainData::sanitize($value, 'metadata.' . $key);
		$this->metadata = MetadataPath::set($this->metadata, $key, $sanitized);

		return $this;
	}

	public function removeMetadata(string $key): static
	{
		if ($this->metadata === []) {
			return $this;
		}

		$this->metadata = MetadataPath::remove($this->metadata, $key);

		return $this;
	}

	/**
	 * Register a {@see RegistryBehavior} or global collection {@see Behavior} during authoring.
	 *
	 * @param class-string<Behavior|RegistryBehavior> $behavior
	 * @param array<string, mixed> $options
	 * @param list<string> $only
	 * @param list<string> $except
	 */
	public function use(string $behavior, array $options = [], array $only = [], array $except = []): static
	{
		if (trim($behavior) !== '' && is_a($behavior, RegistryBehavior::class, true) && ! (new ReflectionClass($behavior))->isAbstract()) {
			if ($only !== [] || $except !== []) {
				throw new InvalidArgumentException("RegistryBehavior '{$behavior}' does not support 'only' or 'except' filters.");
			}

			$sanitizedOptions = PlainData::sanitizeArray($options, sprintf('definitions.use[%s]', $behavior));
			$pending = $this->getPendingRegistryBehaviors();
			$pending[$behavior] = $sanitizedOptions;

			return $this->set('pendingRegistryBehaviors', $pending);
		}

		if (trim($behavior) !== '' && is_a($behavior, Behavior::class, true) && ! (new ReflectionClass($behavior))->isAbstract()) {
			$normalizedOnly = self::normalizeCollectionFilter($only, 'only', $behavior);
			$normalizedExcept = self::normalizeCollectionFilter($except, 'except', $behavior);
			$sanitizedOptions = PlainData::sanitizeArray($options, sprintf('definitions.use[%s]', $behavior));

			$pending = $this->getPendingGlobalBehaviors();
			$pending[] = [
				'behavior' => $behavior,
				'options' => $sanitizedOptions,
				'only' => $normalizedOnly,
				'except' => $normalizedExcept,
			];

			return $this->set('pendingGlobalBehaviors', $pending);
		}

		throw new InvalidArgumentException(sprintf("Invalid behavior '%s'.", $behavior));
	}

	/**
	 * Remove a previously registered {@see RegistryBehavior} during authoring.
	 *
	 * @param class-string<RegistryBehavior> $behavior
	 */
	public function without(string $behavior): static
	{
		if (trim($behavior) === '' || ! is_a($behavior, RegistryBehavior::class, true) || (new ReflectionClass($behavior))->isAbstract()) {
			throw new InvalidArgumentException(sprintf(
				"Definitions::without() only removes RegistryBehavior subclasses; got '%s'.",
				$behavior,
			));
		}

		$pending = $this->getPendingRegistryBehaviors();
		unset($pending[$behavior]);

		if ($pending === []) {
			return $this->remove('pendingRegistryBehaviors');
		}

		return $this->set('pendingRegistryBehaviors', $pending);
	}

	/**
	 * @internal
	 *
	 * @return array<class-string<RegistryBehavior>, array<string, mixed>>
	 */
	public function getPendingRegistryBehaviors(): array
	{
		$raw = $this->get('pendingRegistryBehaviors');
		if ($raw === null) {
			return [];
		}

		if (! is_array($raw)) {
			throw new InvalidDefinitionDataException('Stored pendingRegistryBehaviors on Definitions must be an array.');
		}

		/** @var array<class-string<RegistryBehavior>, array<string, mixed>> $result */
		$result = [];
		foreach ($raw as $class => $options) {
			if (! is_string($class) || ! is_array($options)) {
				throw new InvalidDefinitionDataException('Stored pendingRegistryBehaviors entry on Definitions must map class names to option arrays.');
			}

			/** @var class-string<RegistryBehavior> $class */
			/** @var array<string, mixed> $options */
			$result[$class] = $options;
		}

		return $result;
	}

	/**
	 * @internal
	 */
	public function hasPendingRegistryBehavior(string $behavior): bool
	{
		return array_key_exists($behavior, $this->getPendingRegistryBehaviors());
	}

	/**
	 * @internal
	 *
	 * @return list<array{behavior: class-string<Behavior>, options: array<string, mixed>, only: list<string>, except: list<string>}>
	 */
	public function getPendingGlobalBehaviors(): array
	{
		$raw = $this->get('pendingGlobalBehaviors');
		if ($raw === null) {
			return [];
		}

		if (! is_array($raw)) {
			throw new InvalidDefinitionDataException('Stored pendingGlobalBehaviors on Definitions must be an array.');
		}

		/** @var list<array{behavior: class-string<Behavior>, options: array<string, mixed>, only: list<string>, except: list<string>}> $result */
		$result = [];
		foreach ($raw as $rule) {
			if (
				! is_array($rule)
				|| ! is_string($rule['behavior'] ?? null)
				|| ! is_array($rule['options'] ?? null)
				|| ! is_array($rule['only'] ?? null)
				|| ! is_array($rule['except'] ?? null)
			) {
				throw new InvalidDefinitionDataException('Stored pendingGlobalBehaviors rule on Definitions is malformed.');
			}

			$behavior = $rule['behavior'];
			if (trim($behavior) === '' || ! is_a($behavior, Behavior::class, true) || (new ReflectionClass($behavior))->isAbstract()) {
				throw new InvalidArgumentException(sprintf("Invalid behavior '%s'.", $behavior));
			}

			/** @var class-string<Behavior> $behavior */
			/** @var array<string, mixed> $options */
			$options = $rule['options'];
			$result[] = [
				'behavior' => $behavior,
				'options' => $options,
				'only' => self::normalizeCollectionFilter($rule['only'], 'only', $behavior),
				'except' => self::normalizeCollectionFilter($rule['except'], 'except', $behavior),
			];
		}

		return $result;
	}

	/**
	 * Build an independent, validated, sealed runtime {@see Registry} from a detached working copy.
	 */
	public function build(?ServiceResolverInterface $services = null): Registry
	{
		$working = clone $this;
		$context = new DefinitionBuildContext($working, $services);
		$compiler = new OperationDefinitionCompiler();

		$working->beforeGenerate($context);
		$compiler->beforeGenerate($context);
		$working->runRelationGeneration($context);
		$working->afterGenerate($context);
		$compiler->afterGenerate($context);
		$working->validateBuiltDefinitions($context);

		$runtimeCollections = [];
		foreach ($working->getCollections() as $name => $collection) {
			$runtimeCollections[$name] = $collection->exportDefinition();
		}

		$payload = [
			'kind' => Registry::FORMAT_KIND,
			'version' => Registry::FORMAT_VERSION,
			'collections' => $runtimeCollections,
		];

		if ($working->metadata !== []) {
			$payload['metadata'] = $working->metadata;
		}

		foreach ($working->passthrough as $key => $value) {
			$payload[$key] = $value;
		}

		$registryClass = $working->defaultRegistryClass();
		$registry = $registryClass::fromArray($payload);
		$working->afterBuild($registry);

		return $registry;
	}

	/**
	 * Extension seam executed on the detached working graph before relation field generation.
	 */
	protected function beforeGenerate(DefinitionBuildContext $context): void
	{
	}

	/**
	 * Extension seam executed on the detached working graph after relation field generation
	 * and before structural validation.
	 */
	protected function afterGenerate(DefinitionBuildContext $context): void
	{
	}

	/**
	 * Read-only post-build hook executed once the sealed {@see Registry} has been constructed.
	 */
	protected function afterBuild(Registry $registry): void
	{
	}

	/**
	 * @return class-string<Collection>
	 */
	protected function defaultCollectionClass(): string
	{
		return Collection::class;
	}

	/**
	 * @return class-string<Registry>
	 */
	protected function defaultRegistryClass(): string
	{
		return Registry::class;
	}

	/**
	 * Store authoring-only state that survives snapshots and working clones without entering {@see Registry}.
	 */
	final protected function set(string $key, mixed $value): static
	{
		$this->values[$key] = PlainData::sanitize($value, sprintf('%s.%s', static::class, $key));

		return $this;
	}

	final protected function get(string $key, mixed $default = null): mixed
	{
		return array_key_exists($key, $this->values)
			? $this->values[$key]
			: $default;
	}

	final protected function has(string $key): bool
	{
		return array_key_exists($key, $this->values);
	}

	final protected function remove(string $key): static
	{
		unset($this->values[$key]);

		return $this;
	}

	/**
	 * @param array<array-key, mixed> $data
	 */
	private function restore(array $data, string $caller, bool $sanitize): void
	{
		$parsed = DefinitionEnvelope::parse($data, self::FORMAT_KIND, self::FORMAT_VERSION, $caller);

		if ($sanitize) {
			/** @var array<string, array<string, mixed>> $collections */
			$collections = [];
			foreach ($parsed['collections'] as $name => $collection) {
				/** @var array<string, mixed> $sanitizedCollection */
				$sanitizedCollection = PlainData::sanitizeArray($collection, sprintf('definitions[collections][%s]', $name));
				$collections[$name] = $sanitizedCollection;
			}
			$this->rawCollections = $collections;

			/** @var array<string, mixed> $metadata */
			$metadata = $parsed['metadata'] !== null
				? PlainData::sanitizeArray($parsed['metadata'], 'definitions[metadata]')
				: [];
			$this->metadata = $metadata;

			/** @var array<string, mixed> $values */
			$values = $parsed['values'] !== null
				? PlainData::sanitizeArray($parsed['values'], 'definitions[values]')
				: [];
			$this->values = $values;

			$passthrough = [];
			foreach ($parsed['passthrough'] as $key => $value) {
				$passthrough[$key] = PlainData::sanitize($value, sprintf('definitions[%s]', $key));
			}
			$this->passthrough = $passthrough;
		} else {
			$this->rawCollections = $parsed['collections'];
			$this->metadata = $parsed['metadata'] ?? [];
			$this->values = $parsed['values'] ?? [];
			$this->passthrough = $parsed['passthrough'];
		}

		$this->collections = $this->rawCollections === []
			? []
			: array_fill_keys(array_keys($this->rawCollections), null);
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

		// Each chained dependency can require a pass; run one extra pass to confirm stability.
		$maxPasses = count($relations) + 1;
		$previous = self::countFields($context);
		for ($pass = 0; $pass < $maxPasses; $pass++) {
			foreach ($relations as $relation) {
				$relation->generate($context);
			}

			$current = self::countFields($context);
			if ($current === $previous) {
				return;
			}
			$previous = $current;
		}

		throw new RelationException('Relation field generation did not converge. Check custom BuildableRelationInterface::generate() implementations.');
	}

	private function validateBuiltDefinitions(DefinitionBuildContext $context): void
	{
		foreach ($context->getCollections() as $collection) {
			// Hydrate every field on the working graph and enforce required types during build().
			foreach ($collection->getFields()->getNames() as $fieldName) {
				$collection->getFields()->get($fieldName)->getType();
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
					$relation->validate($context);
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
	 * @param array<array-key, mixed> $names
	 * @return list<string>
	 */
	private static function normalizeCollectionFilter(array $names, string $option, string $behavior): array
	{
		$normalized = [];
		foreach ($names as $name) {
			if (! is_string($name) || trim($name) === '') {
				throw new InvalidArgumentException(sprintf(
					"Global behavior '%s' '%s' filter entries must be non-empty strings.",
					$behavior,
					$option,
				));
			}

			$normalized[] = $name;
		}

		return $normalized;
	}
}
