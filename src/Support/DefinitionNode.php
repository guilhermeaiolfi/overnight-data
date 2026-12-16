<?php

declare(strict_types=1);

namespace ON\Data\Support;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\SealedDefinitionException;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\Plugin\DefinitionPlugin;
use ON\Data\Definition\Registry;

/**
 * Base class for object-owned definition nodes with plain-data state export and restoration.
 *
 * Subclasses declare typed properties with their own defaults and override
 * {@see exportState()} and {@see hydrateState()} for any custom persisted state.
 *
 * @phpstan-consistent-constructor
 */
abstract class DefinitionNode
{
	private readonly Definitions|Registry|self $owner;

	private readonly string $name;

	/**
	 * Hydrated plugin instances or untouched pending plugin payloads, keyed by plugin class.
	 *
	 * @var array<string, DefinitionPlugin|array<string, mixed>>
	 */
	private array $plugins = [];

	final protected function __construct(Definitions|Registry|self $owner, string $name)
	{
		$this->owner = $owner;
		$this->name = $name;
		$this->initialize();
	}

	/**
	 * Create a fresh node with its default typed property values.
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
	 * Restore a node from a previously exported plain-data state array.
	 *
	 * @internal
	 *
	 * @param array<string, mixed> $state
	 * @return static
	 */
	final public static function fromState(Definitions|Registry|self $owner, string $name, array $state): static
	{
		$node = new static($owner, $name);
		$node->hydratePlugins($state);
		$node->hydrateState($state);

		return $node;
	}

	/**
	 * Export this node's complete canonical plain-data array (including class discriminator and plugins).
	 *
	 * @internal
	 *
	 * @return array<string, mixed>
	 */
	final public function exportDefinition(): array
	{
		$data = ['class' => static::class] + $this->exportState();

		$plugins = $this->exportPlugins();
		if ($plugins !== []) {
			$data['extend'] = $plugins;
		}

		// The registry validates each complete collection once, including custom node state.
		return $data;
	}

	final public function getName(): string
	{
		return $this->name;
	}

	final public function getRegistry(): Registry
	{
		if ($this->owner instanceof Registry) {
			return $this->owner;
		}

		if ($this->owner instanceof self) {
			return $this->owner->getRegistry();
		}

		throw new LogicException(sprintf(
			"Draft definition '%s' (%s) does not belong to a built Registry. Call Definitions::build() first.",
			$this->name,
			static::class,
		));
	}

	final public function isSealed(): bool
	{
		return $this->owner instanceof Registry
			|| ($this->owner instanceof self && $this->owner->isSealed());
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
	public function extend(string $class, mixed ...$values): DefinitionPlugin|static
	{
		$this->assertMutable('extend');

		if (count($values) > 1) {
			throw new InvalidArgumentException('extend() accepts at most one plugin value.');
		}

		if (! is_a($class, DefinitionPlugin::class, true)) {
			throw new InvalidDefinitionClassException(sprintf('Invalid plugin class "%s".', $class));
		}

		if (isset($this->plugins[$class])) {
			$plugin = $this->getPlugin($class);
			if ($plugin === null) {
				throw new InvalidDefinitionClassException(sprintf('Invalid plugin class "%s".', $class));
			}
		} else {
			/** @var T $plugin */
			$plugin = DefinitionFactory::create($this, $class, $class, DefinitionPlugin::class, 'plugin');
		}

		if ($values !== []) {
			$plugin->value($values[0]);
		}
		$this->plugins[$class] = $plugin;

		return $values === [] ? $plugin : $this;
	}

	public function hasPlugin(string $class): bool
	{
		return isset($this->plugins[$class]);
	}

	/**
	 * @template T of DefinitionPlugin
	 * @param class-string<T> $class
	 * @return T|null
	 */
	public function getPlugin(string $class): ?DefinitionPlugin
	{
		if (! is_a($class, DefinitionPlugin::class, true)) {
			throw new InvalidDefinitionClassException(sprintf('Invalid plugin class "%s".', $class));
		}

		$entry = $this->plugins[$class] ?? null;
		if ($entry === null) {
			return null;
		}

		if ($entry instanceof DefinitionPlugin) {
			/** @var T $entry */
			return $entry;
		}

		$storedClass = $entry['class'] ?? $class;
		if (! is_string($storedClass) || $storedClass !== $class) {
			throw new InvalidDefinitionClassException(sprintf(
				'Plugin slot "%s" has mismatched class discriminator "%s".',
				$class,
				is_string($storedClass) ? $storedClass : gettype($storedClass),
			));
		}

		$entry['class'] = $class;

		/** @var T $plugin */
		$plugin = DefinitionFactory::restore($this, $class, $entry, $class, 'plugin');
		$this->plugins[$class] = $plugin;

		return $plugin;
	}

	/**
	 * Hook executed during construction for subclass invariant checks and child container setup.
	 */
	protected function initialize(): void
	{
	}

	/**
	 * Export this node's own plain-data state (excluding class discriminator and plugins).
	 *
	 * @return array<string, mixed>
	 */
	protected function exportState(): array
	{
		return [];
	}

	/**
	 * Restore this node's typed properties from a previously exported plain-data state array.
	 *
	 * @param array<string, mixed> $state
	 */
	protected function hydrateState(array $state): void
	{
	}

	protected function owner(): Definitions|Registry|self
	{
		return $this->owner;
	}

	final protected function assertMutable(?string $operation = null): void
	{
		if (! $this->isSealed()) {
			return;
		}

		if ($operation !== null && $operation !== '') {
			throw new SealedDefinitionException(sprintf(
				"Cannot mutate sealed runtime definition '%s' (%s) via %s(). Edit Definitions and call build() instead.",
				$this->name,
				static::class,
				$operation,
			));
		}

		throw new SealedDefinitionException(sprintf(
			"Cannot mutate sealed runtime definition '%s' (%s). Edit Definitions and call build() instead.",
			$this->name,
			static::class,
		));
	}

	/**
	 * Create a new owned child definition node.
	 *
	 * @template T of self
	 * @param class-string<T> $class
	 * @param class-string<T> $expectedType
	 * @return T
	 */
	final protected function createChild(string $name, string $class, string $expectedType, string $context): self
	{
		$this->assertMutable();

		/** @var T $child */
		$child = DefinitionFactory::create($this, $name, $class, $expectedType, $context);

		return $child;
	}

	/**
	 * Restore an owned child definition node from exported state.
	 *
	 * @template T of self
	 * @param array<string, mixed> $state
	 * @param class-string<T> $expectedType
	 * @return T
	 */
	final protected function restoreChild(string $name, array $state, string $expectedType, string $context): self
	{
		/** @var T $child */
		$child = DefinitionFactory::restore($this, $name, $state, $expectedType, $context);

		return $child;
	}

	final protected static function sanitizePlainData(mixed $value, string $path = 'value'): mixed
	{
		return PlainData::sanitize($value, $path);
	}

	/**
	 * @param array<array-key, mixed> $value
	 * @return array<array-key, mixed>
	 */
	final protected static function sanitizePlainDataArray(array $value, string $path = 'value'): array
	{
		return PlainData::sanitizeArray($value, $path);
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private function hydratePlugins(array $state): void
	{
		if (! isset($state['extend']) || ! is_array($state['extend'])) {
			return;
		}

		foreach ($state['extend'] as $pluginClass => $payload) {
			if (is_string($pluginClass) && is_array($payload)) {
				$this->plugins[$pluginClass] = $payload;
			}
		}
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function exportPlugins(): array
	{
		$exported = [];

		foreach ($this->plugins as $pluginClass => $entry) {
			if ($entry instanceof DefinitionPlugin) {
				$exported[$pluginClass] = $entry->exportDefinition();

				continue;
			}

			$exported[$pluginClass] = $entry;
		}

		return $exported;
	}
}
