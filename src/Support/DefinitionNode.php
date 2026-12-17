<?php

declare(strict_types=1);

namespace ON\Data\Support;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\CollectionLookupInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Exception\SealedDefinitionException;
use ON\Data\Definition\Exception\UnbuiltDefinitionException;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\Plugin\DefinitionPlugin;
use ON\Data\Definition\Registry;

/**
 * Minimal object-owned base node backed by private plain-data state.
 *
 * Root ownership determines both mutability ({@see Definitions}) and runtime readiness
 * ({@see Registry}). Persistent configuration flows through {@see set()}, child nodes
 * through {@see child()}, and plugins through {@see extend()}.
 *
 * @phpstan-consistent-constructor
 */
abstract class DefinitionNode
{
	private readonly Definitions|Registry|self $owner;

	private readonly Definitions|Registry $root;

	private readonly string $name;

	/** @var array<string, mixed> */
	private array $values;

	/** @var array<string, array<string, mixed>> */
	private array $rawChildren;

	/** @var array<string, ?self> */
	private array $children;

	/** @var array<string, array<string, mixed>> */
	private array $rawPlugins;

	/** @var array<string, ?DefinitionPlugin> */
	private array $plugins;

	/**
	 * @param array<string, mixed> $values
	 * @param array<string, array<string, mixed>> $rawChildren
	 * @param array<string, array<string, mixed>> $rawPlugins
	 * @param array<string, mixed> $extraState
	 */
	protected function __construct(
		Definitions|Registry|self $owner,
		string $name,
		array $values = [],
		array $rawChildren = [],
		array $rawPlugins = [],
		array $extraState = [],
	) {
		$this->owner = $owner;
		$this->root = ($owner instanceof Definitions || $owner instanceof Registry) ? $owner : $owner->root;
		$this->name = $name;
		$this->values = $values;
		$this->rawChildren = $rawChildren;
		$this->children = $rawChildren === [] ? [] : array_fill_keys(array_keys($rawChildren), null);
		$this->rawPlugins = $rawPlugins;
		$this->plugins = $rawPlugins === [] ? [] : array_fill_keys(array_keys($rawPlugins), null);
		unset($extraState);
	}

	/**
	 * Create a fresh node with sparse defaults.
	 *
	 * @internal
	 *
	 * @return static
	 */
	final public static function createNew(Definitions|Registry|self $owner, string $name): static
	{
		return new static($owner, $name);
	}

	/**
	 * Restore a node from an exported plain-data state array.
	 *
	 * @internal
	 *
	 * @param array<string, mixed> $state
	 * @return static
	 */
	final public static function fromState(Definitions|Registry|self $owner, string $name, array $state): static
	{
		$rawValues = $state['values'] ?? [];
		if (! is_array($rawValues)) {
			throw new InvalidDefinitionDataException(sprintf(
				"Stored values for %s '%s' must be an array.",
				static::class,
				$name,
			));
		}

		if (array_key_exists('metadata', $rawValues) && ! is_array($rawValues['metadata'])) {
			throw new InvalidDefinitionDataException('Stored metadata must be an array.');
		}

		$rawChildrenInput = $state['children'] ?? [];
		if (! is_array($rawChildrenInput)) {
			throw new InvalidDefinitionDataException(sprintf(
				"Stored children for %s '%s' must be an array.",
				static::class,
				$name,
			));
		}

		/** @var array<string, array<string, mixed>> $rawChildren */
		$rawChildren = [];
		foreach ($rawChildrenInput as $slot => $childState) {
			if (! is_string($slot) || $slot === '' || ! is_array($childState)) {
				throw new InvalidDefinitionDataException(sprintf(
					"Stored child '%s' on %s '%s' must be an array.",
					(string) $slot,
					static::class,
					$name,
				));
			}

			/** @var array<string, mixed> $childState */
			$rawChildren[$slot] = $childState;
		}

		$rawPluginsInput = $state['plugins'] ?? [];
		if (! is_array($rawPluginsInput)) {
			throw new InvalidDefinitionDataException(sprintf(
				"Stored plugins for %s '%s' must be an array.",
				static::class,
				$name,
			));
		}

		/** @var array<string, array<string, mixed>> $rawPlugins */
		$rawPlugins = [];
		foreach ($rawPluginsInput as $pluginClass => $pluginState) {
			if (! is_string($pluginClass) || $pluginClass === '' || ! is_array($pluginState)) {
				throw new InvalidDefinitionDataException(sprintf(
					"Stored plugin '%s' on %s '%s' must be an array.",
					(string) $pluginClass,
					static::class,
					$name,
				));
			}

			/** @var array<string, mixed> $pluginState */
			$rawPlugins[$pluginClass] = $pluginState;
		}

		/** @var array<string, mixed> $rawValues */
		return new static($owner, $name, $rawValues, $rawChildren, $rawPlugins, $state);
	}

	/**
	 * Export this node's complete canonical plain-data array.
	 *
	 * @internal
	 *
	 * @return array<string, mixed>
	 */
	final public function exportDefinition(): array
	{
		$data = [
			'class' => static::class,
		];

		if ($this->values !== []) {
			$data['values'] = $this->values;
		}

		$children = $this->exportChildren();
		if ($children !== []) {
			$data['children'] = $children;
		}

		$plugins = $this->exportPlugins();
		if ($plugins !== []) {
			$data['plugins'] = $plugins;
		}

		return $data + $this->exportExtraState();
	}

	final public function getName(): string
	{
		return $this->name;
	}

	final public function isBuilt(): bool
	{
		return $this->root instanceof Registry;
	}

	final public function assertBuilt(?string $context = null): void
	{
		if ($this->root instanceof Registry) {
			return;
		}

		throw new UnbuiltDefinitionException(sprintf(
			"Cannot use authoring definition '%s' (%s)%s. Call Definitions::build() and pass the built Registry collection instead.",
			$this->name,
			static::class,
			$context !== null && $context !== '' ? ' in ' . $context : '',
		));
	}

	final public function getRegistry(): Registry
	{
		if (! $this->root instanceof Registry) {
			throw new UnbuiltDefinitionException(sprintf(
				"Definition '%s' (%s) belongs to unbuilt Definitions and has no runtime Registry yet.",
				$this->name,
				static::class,
			));
		}

		return $this->root;
	}

	final public function __clone()
	{
		throw new LogicException('Definition nodes cannot be cloned.');
	}

	/**
	 * Create or resume a plugin on this node.
	 *
	 * Omit the value to enter the plugin; {@see DefinitionPlugin::end()} returns this host.
	 * Pass a value to store it on the plugin and stay on this host.
	 *
	 * @template T of DefinitionPlugin
	 * @param class-string<T> $class
	 * @return ($values is array{} ? T : static)
	 */
	final public function extend(string $class, mixed ...$values): DefinitionPlugin|static
	{
		$this->assertMutable();

		if (count($values) > 1) {
			throw new InvalidArgumentException('extend() accepts at most one plugin value.');
		}

		if (! is_a($class, DefinitionPlugin::class, true)) {
			throw new InvalidDefinitionClassException(sprintf('Invalid plugin class "%s".', $class));
		}

		$hasValue = $values !== [];
		$sanitizedValue = $hasValue
			? PlainData::sanitize($values[0], sprintf('%s.extend[%s].value', $this->name, $class))
			: null;

		if (array_key_exists($class, $this->plugins)) {
			$plugin = $this->getPlugin($class);
			if ($plugin === null) {
				throw new InvalidDefinitionClassException(sprintf('Invalid plugin class "%s".', $class));
			}
		} else {
			/** @var T $plugin */
			$plugin = DefinitionFactory::create($this, $class, $class, DefinitionPlugin::class, 'plugin');
			$this->plugins[$class] = $plugin;
		}

		if ($hasValue) {
			$plugin->value($sanitizedValue);
		}

		return $hasValue ? $this : $plugin;
	}

	final public function hasPlugin(string $class): bool
	{
		return array_key_exists($class, $this->plugins);
	}

	/**
	 * @template T of DefinitionPlugin
	 * @param class-string<T> $class
	 * @return T|null
	 */
	final public function getPlugin(string $class): ?DefinitionPlugin
	{
		if (! is_a($class, DefinitionPlugin::class, true)) {
			throw new InvalidDefinitionClassException(sprintf('Invalid plugin class "%s".', $class));
		}

		if (! array_key_exists($class, $this->plugins)) {
			return null;
		}

		$cached = $this->plugins[$class];
		if ($cached !== null) {
			/** @var T $cached */
			return $cached;
		}

		$slot = $this->rawPlugins[$class];
		$storedClass = $slot['class'] ?? $class;
		if (! is_string($storedClass) || $storedClass !== $class) {
			throw new InvalidDefinitionClassException(sprintf(
				'Plugin slot "%s" has mismatched class discriminator "%s".',
				$class,
				is_string($storedClass) ? $storedClass : gettype($storedClass),
			));
		}

		$slot['class'] = $class;

		/** @var T $plugin */
		$plugin = DefinitionFactory::restore($this, $class, $slot, $class, 'plugin');
		$this->plugins[$class] = $plugin;
		unset($this->rawPlugins[$class]);

		return $plugin;
	}

	final protected function assertMutable(): void
	{
		if ($this->root instanceof Registry) {
			throw new SealedDefinitionException(sprintf(
				"Cannot modify sealed definition '%s' (%s) after building.",
				$this->name,
				static::class,
			));
		}
	}

	final protected function root(): Definitions|Registry
	{
		return $this->root;
	}

	final protected function collectionLookup(): CollectionLookupInterface
	{
		return $this->root;
	}

	final protected function owner(): Definitions|Registry|self
	{
		return $this->owner;
	}

	final protected function set(string $key, mixed $value): static
	{
		$this->assertMutable();
		$this->values[$key] = PlainData::sanitize($value, sprintf('%s.%s', $this->name, $key));

		return $this;
	}

	/**
	 * Atomically validate and store multiple configuration entries at once.
	 *
	 * @param array<string, mixed> $values
	 */
	final protected function setMany(array $values): static
	{
		$this->assertMutable();

		$sanitized = [];
		foreach ($values as $key => $value) {
			$sanitized[$key] = PlainData::sanitize($value, sprintf('%s.%s', $this->name, $key));
		}

		foreach ($sanitized as $key => $value) {
			$this->values[$key] = $value;
		}

		return $this;
	}

	final protected function remove(string $key): static
	{
		$this->assertMutable();
		unset($this->values[$key]);

		return $this;
	}

	final protected function has(string $key): bool
	{
		return array_key_exists($key, $this->values);
	}

	final protected function get(string $key, mixed $default = null): mixed
	{
		return array_key_exists($key, $this->values)
			? $this->values[$key]
			: $default;
	}

	/**
	 * @return array<string, mixed>
	 */
	final protected function getValues(): array
	{
		return $this->values;
	}

	final protected function getString(string $key, string $default = ''): string
	{
		if (! array_key_exists($key, $this->values)) {
			return $default;
		}

		$value = $this->values[$key];
		if (! is_string($value)) {
			throw new InvalidDefinitionDataException(sprintf(
				"Stored '%s' on %s '%s' must be a string, %s given.",
				$key,
				static::class,
				$this->name,
				get_debug_type($value),
			));
		}

		return $value;
	}

	final protected function getNullableString(string $key, ?string $default = null): ?string
	{
		if (! array_key_exists($key, $this->values)) {
			return $default;
		}

		$value = $this->values[$key];
		if ($value === null || is_string($value)) {
			return $value;
		}

		throw new InvalidDefinitionDataException(sprintf(
			"Stored '%s' on %s '%s' must be a string or null, %s given.",
			$key,
			static::class,
			$this->name,
			get_debug_type($value),
		));
	}

	final protected function getBool(string $key, bool $default = false): bool
	{
		if (! array_key_exists($key, $this->values)) {
			return $default;
		}

		$value = $this->values[$key];
		if (! is_bool($value)) {
			throw new InvalidDefinitionDataException(sprintf(
				"Stored '%s' on %s '%s' must be a bool, %s given.",
				$key,
				static::class,
				$this->name,
				get_debug_type($value),
			));
		}

		return $value;
	}

	final protected function getNullableBool(string $key, ?bool $default = null): ?bool
	{
		if (! array_key_exists($key, $this->values)) {
			return $default;
		}

		$value = $this->values[$key];
		if ($value === null || is_bool($value)) {
			return $value;
		}

		throw new InvalidDefinitionDataException(sprintf(
			"Stored '%s' on %s '%s' must be a bool or null, %s given.",
			$key,
			static::class,
			$this->name,
			get_debug_type($value),
		));
	}

	final protected function getInt(string $key, int $default = 0): int
	{
		if (! array_key_exists($key, $this->values)) {
			return $default;
		}

		$value = $this->values[$key];
		if (! is_int($value)) {
			throw new InvalidDefinitionDataException(sprintf(
				"Stored '%s' on %s '%s' must be an int, %s given.",
				$key,
				static::class,
				$this->name,
				get_debug_type($value),
			));
		}

		return $value;
	}

	final protected function getNullableInt(string $key, ?int $default = null): ?int
	{
		if (! array_key_exists($key, $this->values)) {
			return $default;
		}

		$value = $this->values[$key];
		if ($value === null || is_int($value)) {
			return $value;
		}

		throw new InvalidDefinitionDataException(sprintf(
			"Stored '%s' on %s '%s' must be an int or null, %s given.",
			$key,
			static::class,
			$this->name,
			get_debug_type($value),
		));
	}

	/**
	 * @param array<array-key, mixed> $default
	 * @return array<array-key, mixed>
	 */
	final protected function getArray(string $key, array $default = []): array
	{
		if (! array_key_exists($key, $this->values)) {
			return $default;
		}

		$value = $this->values[$key];
		if (! is_array($value)) {
			if ($key === 'metadata') {
				throw new InvalidDefinitionDataException('Stored metadata must be an array.');
			}

			throw new InvalidDefinitionDataException(sprintf(
				"Stored '%s' on %s '%s' must be an array, %s given.",
				$key,
				static::class,
				$this->name,
				get_debug_type($value),
			));
		}

		return $value;
	}

	/**
	 * Create or resume a nested child node stored lazily under a reserved child slot.
	 *
	 * @template T of self
	 * @param class-string<T> $class
	 * @param class-string $expectedInterface
	 * @return T
	 */
	final protected function child(string $slot, string $class, string $expectedInterface, string $context = 'child'): self
	{
		$this->assertMutable();

		if (array_key_exists($slot, $this->children)) {
			$existing = $this->getChild($slot, $expectedInterface, $context);
			if ($existing === null || $existing::class !== $class) {
				throw new InvalidDefinitionClassException(sprintf('Invalid %s class "%s".', $context, $class));
			}

			/** @var T $existing */
			return $existing;
		}

		$created = DefinitionFactory::create($this, $slot, $class, $expectedInterface, $context);
		$this->children[$slot] = $created;

		/** @var T $created */
		return $created;
	}

	final protected function hasChild(string $slot): bool
	{
		return array_key_exists($slot, $this->children);
	}

	/**
	 * Lazily restore an existing child node from its slot without modifying configuration.
	 *
	 * @template T of object
	 * @param class-string<T> $expectedInterface
	 * @return (T&self)|null
	 */
	final protected function getChild(string $slot, string $expectedInterface, string $context = 'child'): ?self
	{
		if (! array_key_exists($slot, $this->children)) {
			return null;
		}

		$cached = $this->children[$slot];
		if ($cached !== null) {
			if (! $cached instanceof $expectedInterface) {
				throw new InvalidDefinitionClassException(sprintf('Invalid %s class "%s".', $context, $cached::class));
			}

			/** @var T&self $cached */
			return $cached;
		}

		$raw = $this->rawChildren[$slot];

		/** @var T&self $restored */
		$restored = DefinitionFactory::restore($this, $slot, $raw, $expectedInterface, $context);
		$this->children[$slot] = $restored;
		unset($this->rawChildren[$slot]);

		return $restored;
	}

	/**
	 * Structural serialization extension hook for {@see Collection} member maps.
	 *
	 * Ordinary definition subclasses should store state via {@see set()} and {@see child()}
	 * rather than overriding this method.
	 *
	 * @return array<string, mixed>
	 */
	protected function exportExtraState(): array
	{
		return [];
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function exportChildren(): array
	{
		if ($this->children === []) {
			return [];
		}

		$exported = [];
		foreach ($this->children as $slot => $child) {
			$exported[$slot] = $child !== null
				? $child->exportDefinition()
				: $this->rawChildren[$slot];
		}

		return $exported;
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function exportPlugins(): array
	{
		if ($this->plugins === []) {
			return [];
		}

		$exported = [];
		foreach ($this->plugins as $class => $plugin) {
			$exported[$class] = $plugin !== null
				? $plugin->exportDefinition()
				: $this->rawPlugins[$class];
		}

		return $exported;
	}
}
