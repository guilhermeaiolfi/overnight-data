<?php

declare(strict_types=1);

namespace ON\Data\Definition\Internal;

use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Support\DefinitionNode;

/**
 * An explicit runtime class belongs to the editable source. The registry stores
 * the resolved class in the node's class discriminator instead.
 *
 * @internal
 * @template T of object
 */
trait RuntimeClassTrait
{
	/** @var class-string<T&DefinitionNode>|null */
	private ?string $runtimeClass = null;

	/** @param class-string<T> $class */
	public function runtimeClass(string $class): static
	{
		DefinitionFactory::assertRuntimeClass($class, self::RUNTIME_TYPE, self::RUNTIME_KIND);
		$this->runtimeClass = $class;

		return $this;
	}

	/** @return class-string<T&DefinitionNode> */
	public function getRuntimeClass(): string
	{
		$class = $this->runtimeClass ?? $this->defaultRuntimeClass();
		DefinitionFactory::assertRuntimeClass($class, self::RUNTIME_TYPE, self::RUNTIME_KIND);

		return $class;
	}

	protected function exportState(): array
	{
		$state = parent::exportState();
		if ($this->runtimeClass !== null) {
			$state['runtimeClass'] = $this->runtimeClass;
		}

		return $state;
	}

	protected function exportRuntimeState(): array
	{
		$state = parent::exportRuntimeState();
		unset($state['runtimeClass']);

		return $state;
	}

	protected function hydrateState(array $state): void
	{
		parent::hydrateState($state);

		// Widget option updates may hydrate only a subset of the state.
		if (! array_key_exists('runtimeClass', $state)) {
			return;
		}

		$class = $state['runtimeClass'];
		if ($class === null) {
			$this->runtimeClass = null;

			return;
		}
		if (! is_string($class) || $class === '') {
			throw new InvalidDefinitionDataException(sprintf(
				"Stored runtimeClass for %s '%s' must be a non-empty class-string.",
				self::RUNTIME_KIND,
				$this->getName(),
			));
		}

		$this->runtimeClass($class);
	}
}
