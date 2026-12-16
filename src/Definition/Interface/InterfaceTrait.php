<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Support\DefinitionNode;

trait InterfaceTrait
{
	protected ?InterfaceInterface $interface = null;

	/** @var array<string, mixed>|null */
	private ?array $pendingInterface = null;

	/**
	 * @template T of InterfaceInterface
	 * @param class-string<T> $className
	 * @return T
	 */
	public function interface(string $className): InterfaceInterface
	{
		if ($this->interface !== null || $this->pendingInterface !== null) {
			$interface = $this->getInterface();
			if ($interface::class !== $className) {
				throw new InvalidDefinitionClassException(sprintf('Invalid interface class "%s".', $className));
			}

			/** @var T $interface */
			return $interface;
		}

		/** @var T $interface */
		$interface = DefinitionFactory::createInterface($this, 'interface', $className);
		$this->interface = $interface;

		return $interface;
	}

	public function hasInterface(): bool
	{
		return $this->interface !== null || $this->pendingInterface !== null;
	}

	public function getInterface(): InterfaceInterface
	{
		if ($this->interface !== null) {
			return $this->interface;
		}

		if ($this->pendingInterface === null) {
			throw new InvalidDefinitionClassException('Interface definition is not configured.');
		}

		$this->interface = DefinitionFactory::restoreInterface($this, 'interface', $this->pendingInterface);
		$this->pendingInterface = null;

		return $this->interface;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	protected function hydrateInterfaceState(array $state): void
	{
		$this->interface = null;
		$this->pendingInterface = isset($state['interface']) && is_array($state['interface'])
			? $state['interface']
			: null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	protected function exportInterfaceState(): ?array
	{
		if ($this->interface !== null) {
			if (! $this->interface instanceof DefinitionNode) {
				throw new InvalidDefinitionClassException(sprintf(
					'Interface class "%s" must extend %s.',
					$this->interface::class,
					DefinitionNode::class,
				));
			}

			return $this->interface->exportDefinition();
		}

		if ($this->pendingInterface !== null) {
			/** @var array<string, mixed> $sanitized */
			$sanitized = PlainData::sanitizeArray($this->pendingInterface, static::class . '.interface');

			return $sanitized;
		}

		return null;
	}
}
