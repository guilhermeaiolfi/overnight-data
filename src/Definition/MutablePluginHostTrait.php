<?php

declare(strict_types=1);

namespace ON\Data\Definition;

use InvalidArgumentException;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\Plugin\DefinitionPlugin;

/**
 * Authoring plugin-host capability shared by mutable definition nodes
 * ({@see Collection\MutableCollection}, {@see Field\MutableField}, and mutable relations).
 *
 * Read-only runtime nodes do not use this trait and do not expose {@see extend()}.
 */
trait MutablePluginHostTrait
{
	/**
	 * Create or resume a plugin on this authoring node.
	 *
	 * Omit the value to enter a mutable plugin; its `end()` returns this host.
	 * Pass a value for a one-value plugin and stay on this host.
	 *
	 * @template T of DefinitionPlugin
	 * @param class-string<T> $class
	 * @return ($values is array{} ? T : static)
	 */
	public function extend(string $class, mixed ...$values): DefinitionPlugin|static
	{
		if (count($values) > 1) {
			throw new InvalidArgumentException('extend() accepts at most one plugin value.');
		}

		if (! is_a($class, DefinitionPlugin::class, true)) {
			throw new InvalidDefinitionClassException(sprintf('Invalid plugin class "%s".', $class));
		}

		if ($values !== []) {
			if ($this->getPlugin($class) instanceof MutableDefinitionInterface) {
				throw new InvalidDefinitionClassException(sprintf(
					'Cannot replace configured plugin "%s" with a single value.',
					$class,
				));
			}

			$sanitized = PlainData::sanitize($values[0], $class . '.value');

			/** @var DefinitionPlugin $plugin */
			$plugin = DefinitionFactory::restoreRuntime(
				$this,
				$class,
				['class' => $class, 'value' => $sanitized],
				$class,
				'plugin',
			);
			if (! array_key_exists('value', $plugin->exportDefinition())) {
				throw new InvalidDefinitionClassException(sprintf('Plugin "%s" does not store a single value.', $class));
			}

			$this->setPluginSlot($class, $plugin);

			return $this;
		}

		if (! is_a($class, MutableDefinitionInterface::class, true)) {
			throw new InvalidDefinitionClassException(sprintf(
				'Plugin class "%s" is read-only and cannot be entered via extend(). Use a mutable plugin class implementing %s, or pass a value for one-value plugins.',
				$class,
				MutableDefinitionInterface::class,
			));
		}

		/** @var T $plugin */
		$plugin = $this->createOrResumeMutablePlugin($class);

		return $plugin;
	}

	/**
	 * @template T of DefinitionPlugin
	 * @param class-string<T> $class
	 * @return T
	 */
	private function createOrResumeMutablePlugin(string $class): DefinitionPlugin
	{
		$existingSlot = $this->findPluginSlotForAuthoringClass($class);
		if ($existingSlot !== null) {
			$existing = $this->getPlugin($class);
			if ($existing === null || $existing::class !== $class) {
				throw new InvalidDefinitionClassException(sprintf(
					'Cannot redefine plugin slot "%s" with class "%s".',
					$existingSlot,
					$class,
				));
			}

			/** @var T $existing */
			return $existing;
		}

		/** @var T&MutableDefinitionInterface $plugin */
		$plugin = DefinitionFactory::createAuthoring($this, $class, $class, DefinitionPlugin::class, 'plugin');
		$slotKey = $plugin->getRuntimeClass();
		DefinitionFactory::assertRuntimeClass($slotKey, DefinitionPlugin::class, 'plugin');

		$occupied = $this->getRawPluginSlot($slotKey);
		if ($occupied !== null) {
			$occupiedClass = $occupied instanceof DefinitionPlugin
				? $occupied::class
				: (is_string($occupied['class'] ?? null) ? $occupied['class'] : $slotKey);

			throw new InvalidDefinitionClassException(sprintf(
				'Cannot attach plugin "%s" to runtime slot "%s"; slot is already occupied by "%s".',
				$class,
				$slotKey,
				$occupiedClass,
			));
		}

		$this->setPluginSlot($slotKey, $plugin);

		return $plugin;
	}
}
