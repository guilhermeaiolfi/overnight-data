<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\MutableDefinitionInterface;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Support\DefinitionNode;

/**
 * Structurally read-only display widget access for {@see UiDefinitionPlugin}.
 */
trait DisplayTrait
{
	protected ?DisplayInterface $display = null;

	/** @var array<string, mixed>|null */
	protected ?array $pendingDisplay = null;

	public function hasDisplay(): bool
	{
		return $this->display !== null || $this->pendingDisplay !== null;
	}

	public function getDisplay(): ?DisplayInterface
	{
		if ($this->display !== null) {
			return $this->display;
		}

		if ($this->pendingDisplay === null) {
			return null;
		}

		$this->display = $this instanceof MutableDefinitionInterface
			? DefinitionFactory::restoreAuthoringDisplay($this, 'display', $this->pendingDisplay)
			: DefinitionFactory::restoreRuntimeDisplay($this, 'display', $this->pendingDisplay);
		$this->pendingDisplay = null;

		return $this->display;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	protected function hydrateDisplayState(array $state): void
	{
		$this->display = null;
		$this->pendingDisplay = isset($state['display']) && is_array($state['display'])
			? $state['display']
			: null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	protected function exportDisplayState(): ?array
	{
		if ($this->display !== null) {
			if (! $this->display instanceof DefinitionNode) {
				throw new InvalidDefinitionClassException(sprintf(
					'Display class "%s" must extend %s.',
					$this->display::class,
					DefinitionNode::class,
				));
			}

			return $this->display->exportDefinition();
		}

		return $this->pendingDisplay;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	protected function exportRuntimeDisplayState(): ?array
	{
		$display = $this->getDisplay();
		if ($display === null) {
			return null;
		}

		if (! $display instanceof DefinitionNode) {
			throw new InvalidDefinitionClassException(sprintf(
				'Display class "%s" must extend %s.',
				$display::class,
				DefinitionNode::class,
			));
		}

		return $display->exportRuntimeDefinition();
	}
}
