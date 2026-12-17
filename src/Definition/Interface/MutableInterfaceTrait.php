<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use Exception;
use InvalidArgumentException;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\Internal\RuntimeClassTrait;
use ON\Data\Support\DefinitionNode;
use Throwable;

/**
 * Shared authoring mutators for mutable interface widget subclasses.
 */
trait MutableInterfaceTrait
{
	/** @use RuntimeClassTrait<InterfaceInterface> */
	use RuntimeClassTrait;

	private const string RUNTIME_TYPE = InterfaceInterface::class;

	private const string RUNTIME_KIND = 'interface';

	/**
	 * @param array<string, mixed> $options
	 */
	public function setOptions(array $options): static
	{
		$sanitized = PlainData::sanitizeArray($options, static::class . '.options');
		$known = $this->exportState();
		unset($known['runtimeClass']);

		foreach (array_keys($sanitized) as $key) {
			if (! is_string($key) || ! array_key_exists($key, $known)) {
				throw new InvalidArgumentException(sprintf('There is no property %s in %s.', (string) $key, static::class));
			}
		}

		try {
			/** @var array<string, mixed> $sanitized */
			$this->hydrateState($sanitized);
		} catch (Throwable $exception) {
			$this->hydrateState($known);

			throw $exception;
		}

		return $this;
	}

	public function end(): DefinitionNode
	{
		$owner = $this->owner();
		if (! $owner instanceof DefinitionNode) {
			throw new Exception('Interface owner is invalid.');
		}

		return $owner;
	}

	/**
	 * @return class-string<InterfaceInterface&DefinitionNode>
	 */
	abstract protected function defaultRuntimeClass(): string;
}
