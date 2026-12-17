<?php

declare(strict_types=1);

namespace ON\Data\Support;

use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\UnbuiltDefinitionException;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\MutableDefinitionInterface;
use ON\Data\Definition\Plugin\DefinitionPlugin;
use ON\Data\Definition\Registry;

/**
 * Base class for structurally read-only object-owned definition nodes with plain-data
 * state export and restoration.
 *
 * Read-only runtime nodes extend this class directly and expose getters only.
 * Mutable authoring subclasses extend their read-only runtime base class and implement
 * {@see MutableDefinitionInterface}; during {@see Definitions::build()}, every mutable node
 * exports itself as its read-only runtime class.
 *
 * @phpstan-consistent-constructor
 */
abstract class DefinitionNode
{
	/**
	 * Hydrated plugin instances or untouched pending plugin payloads, keyed by runtime plugin class.
	 *
	 * @var array<string, DefinitionPlugin|array<string, mixed>>
	 */
	private array $plugins = [];

	/**
	 * @param array<string, mixed> $state
	 */
	protected function __construct(
		private readonly Definitions|Registry|self $owner,
		private readonly string $name,
		array $state = [],
	) {
		$this->hydratePlugins($state);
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
		$node = new static($owner, $name, $state);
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

	/**
	 * Export this node's complete canonical plain-data array for read-only runtime {@see Registry} hydration.
	 *
	 * Converts mutable authoring classes (including attached plugins and owned child nodes) to their
	 * concrete read-only runtime classes.
	 *
	 * @internal
	 *
	 * @return array<string, mixed>
	 */
	final public function exportRuntimeDefinition(): array
	{
		$runtimeClass = $this->resolveRuntimeClass();
		$data = ['class' => $runtimeClass] + $this->exportRuntimeState();

		$plugins = $this->exportRuntimePlugins();
		if ($plugins !== []) {
			$data['extend'] = $plugins;
		}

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

		throw new UnbuiltDefinitionException(sprintf(
			"Authoring definition '%s' (%s) does not belong to a built Registry. Call Definitions::build() first.",
			$this->name,
			static::class,
		));
	}

	final public function isBuilt(): bool
	{
		if ($this instanceof MutableDefinitionInterface) {
			return false;
		}

		return $this->owner instanceof Registry
			|| ($this->owner instanceof self && $this->owner->isBuilt());
	}

	final public function __clone()
	{
		throw new LogicException('Definition nodes cannot be cloned.');
	}

	public function hasPlugin(string $class): bool
	{
		if (isset($this->plugins[$class])) {
			return true;
		}

		return $this instanceof MutableDefinitionInterface && $this->findPluginSlotForAuthoringClass($class) !== null;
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

		$slotKey = $class;
		$entry = $this->plugins[$slotKey] ?? null;

		if ($entry === null) {
			if (! $this instanceof MutableDefinitionInterface) {
				return null;
			}

			$matchedSlot = $this->findPluginSlotForAuthoringClass($class);
			if ($matchedSlot === null) {
				return null;
			}

			$slotKey = $matchedSlot;
			$entry = $this->plugins[$slotKey];
		}

		if ($entry instanceof DefinitionPlugin) {
			if (! $entry instanceof $class) {
				return null;
			}

			/** @var T $entry */
			return $entry;
		}

		$storedClass = $entry['class'] ?? $slotKey;
		if (! is_string($storedClass) || $storedClass === '') {
			throw new InvalidDefinitionClassException(sprintf(
				'Plugin slot "%s" has mismatched class discriminator "%s".',
				$slotKey,
				gettype($storedClass),
			));
		}

		if (! $this instanceof MutableDefinitionInterface) {
			if ($storedClass !== $class) {
				throw new InvalidDefinitionClassException(sprintf(
					'Plugin slot "%s" has mismatched class discriminator "%s".',
					$class,
					$storedClass,
				));
			}

			$entry['class'] = $class;

			/** @var T $plugin */
			$plugin = DefinitionFactory::restoreRuntime($this, $class, $entry, $class, 'plugin');
			$this->plugins[$slotKey] = $plugin;

			return $plugin;
		}

		if (! is_a($storedClass, $class, true)) {
			throw new InvalidDefinitionClassException(sprintf(
				'Plugin slot "%s" has mismatched class discriminator "%s".',
				$slotKey,
				$storedClass,
			));
		}

		$entry['class'] = $storedClass;

		/** @var T $plugin */
		$plugin = DefinitionFactory::restore($this, $slotKey, $entry, $class, 'plugin');
		$this->plugins[$slotKey] = $plugin;

		return $plugin;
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
	 * Export this node's own plain-data state for runtime {@see Registry} hydration.
	 *
	 * Override when a node owns nested child {@see DefinitionNode} objects or authoring-only
	 * properties (such as `runtimeClass`) so nested children export their runtime classes.
	 *
	 * @return array<string, mixed>
	 */
	protected function exportRuntimeState(): array
	{
		return $this->exportState();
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

	/**
	 * Create a new owned mutable child definition node during authoring.
	 *
	 * @template T of self
	 * @param class-string<T> $class
	 * @param class-string<T> $expectedType
	 * @return T
	 */
	final protected function createChild(string $name, string $class, string $expectedType, string $context): self
	{
		/** @var T $child */
		$child = DefinitionFactory::createAuthoring($this, $name, $class, $expectedType, $context);

		return $child;
	}

	/**
	 * Restore an owned child definition node from exported state.
	 *
	 * Automatically enforces read-only runtime classes when called on a runtime node.
	 *
	 * @template T of self
	 * @param array<string, mixed> $state
	 * @param class-string<T> $expectedType
	 * @return T
	 */
	final protected function restoreChild(string $name, array $state, string $expectedType, string $context): self
	{
		if ($this instanceof MutableDefinitionInterface) {
			/** @var T $child */
			$child = DefinitionFactory::restoreAuthoring($this, $name, $state, $expectedType, $context);

			return $child;
		}

		/** @var T $child */
		$child = DefinitionFactory::restoreRuntime($this, $name, $state, $expectedType, $context);

		return $child;
	}

	/**
	 * Export an owned child node (or hydrate a pending child payload) as a runtime definition array.
	 *
	 * @param array<string, mixed>|null $pending
	 * @param class-string $expectedType
	 * @return array<string, mixed>|null
	 */
	final protected function exportRuntimeChild(
		string $name,
		?self $child,
		?array $pending,
		string $expectedType,
		string $context,
	): ?array {
		if ($child !== null) {
			return $child->exportRuntimeDefinition();
		}

		if ($pending === null) {
			return null;
		}

		/** @var self $restored */
		$restored = DefinitionFactory::restore($this, $name, $pending, $expectedType, $context);

		return $restored->exportRuntimeDefinition();
	}

	/**
	 * Internal helper for {@see MutablePluginHostTrait} to store a plugin under its runtime slot key.
	 *
	 * @internal
	 */
	final protected function setPluginSlot(string $slotKey, DefinitionPlugin $plugin): void
	{
		$this->plugins[$slotKey] = $plugin;
	}

	/**
	 * Internal helper for {@see MutablePluginHostTrait} to look up a raw plugin slot entry.
	 *
	 * @internal
	 *
	 * @return DefinitionPlugin|array<string, mixed>|null
	 */
	final protected function getRawPluginSlot(string $slotKey): DefinitionPlugin|array|null
	{
		return $this->plugins[$slotKey] ?? null;
	}

	/**
	 * Internal helper for {@see MutablePluginHostTrait} to find a slot holding a given authoring plugin class.
	 *
	 * @internal
	 */
	final protected function findPluginSlotForAuthoringClass(string $class): ?string
	{
		foreach ($this->plugins as $slotKey => $entry) {
			if ($entry instanceof DefinitionPlugin) {
				if ($entry::class === $class || $entry instanceof $class) {
					return $slotKey;
				}

				continue;
			}

			$storedClass = $entry['class'] ?? null;
			if (is_string($storedClass) && ($storedClass === $class || is_a($storedClass, $class, true))) {
				return $slotKey;
			}
		}

		return null;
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
	 * @return class-string<self>
	 */
	private function resolveRuntimeClass(): string
	{
		if (! $this instanceof MutableDefinitionInterface) {
			DefinitionFactory::assertRuntimeClass(static::class, self::class, 'definition');

			return static::class;
		}

		$runtimeClass = $this->getRuntimeClass();
		DefinitionFactory::assertRuntimeClass($runtimeClass, self::class, 'definition');

		return $runtimeClass;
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

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function exportRuntimePlugins(): array
	{
		$exported = [];

		foreach ($this->plugins as $slotKey => $entry) {
			if ($entry instanceof DefinitionPlugin) {
				$plugin = $entry;
			} else {
				/** @var DefinitionPlugin $plugin */
				$plugin = DefinitionFactory::restore($this, $slotKey, $entry, DefinitionPlugin::class, 'plugin');
			}

			$runtimeData = $plugin->exportRuntimeDefinition();
			/** @var string $runtimeClass */
			$runtimeClass = $runtimeData['class'];
			$exported[$runtimeClass] = $runtimeData;
		}

		return $exported;
	}
}
