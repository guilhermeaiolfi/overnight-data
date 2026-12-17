<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\MutableDefinitionInterface;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Support\DefinitionNode;

/**
 * Structurally read-only interface widget access for {@see UiDefinitionPlugin}.
 */
trait InterfaceTrait
{
	protected ?InterfaceInterface $interface = null;

	/** @var array<string, mixed>|null */
	protected ?array $pendingInterface = null;

	public function hasInterface(): bool
	{
		return $this->interface !== null || $this->pendingInterface !== null;
	}

	public function getInterface(): ?InterfaceInterface
	{
		if ($this->interface !== null) {
			return $this->interface;
		}

		if ($this->pendingInterface === null) {
			return null;
		}

		$this->interface = $this instanceof MutableDefinitionInterface
			? DefinitionFactory::restoreAuthoringInterface($this, 'interface', $this->pendingInterface)
			: DefinitionFactory::restoreRuntimeInterface($this, 'interface', $this->pendingInterface);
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

		return $this->pendingInterface;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	protected function exportRuntimeInterfaceState(): ?array
	{
		$interface = $this->getInterface();
		if ($interface === null) {
			return null;
		}

		if (! $interface instanceof DefinitionNode) {
			throw new InvalidDefinitionClassException(sprintf(
				'Interface class "%s" must extend %s.',
				$interface::class,
				DefinitionNode::class,
			));
		}

		return $interface->exportRuntimeDefinition();
	}
}
