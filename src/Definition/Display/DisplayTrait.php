<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Support\DefinitionNode;

trait DisplayTrait
{
	protected ?DisplayInterface $display = null;

	/** @var array<string, mixed>|null */
	private ?array $pendingDisplay = null;

	/**
	 * @template T of DisplayInterface
	 * @param class-string<T> $type
	 * @return T
	 */
	public function display(string $type = RawDisplay::class): DisplayInterface
	{
		if ($this->display !== null || $this->pendingDisplay !== null) {
			$display = $this->getDisplay();
			if ($display::class !== $type) {
				throw new InvalidDefinitionClassException(sprintf('Invalid display class "%s".', $type));
			}

			/** @var T $display */
			return $display;
		}

		/** @var T $display */
		$display = DefinitionFactory::createDisplay($this, 'display', $type);
		$this->display = $display;

		return $display;
	}

	public function hasDisplay(): bool
	{
		return $this->display !== null || $this->pendingDisplay !== null;
	}

	public function getDisplay(): DisplayInterface
	{
		if ($this->display !== null) {
			return $this->display;
		}

		if ($this->pendingDisplay === null) {
			return $this->display(RawDisplay::class);
		}

		$this->display = DefinitionFactory::restoreDisplay($this, 'display', $this->pendingDisplay);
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

		if ($this->pendingDisplay !== null) {
			/** @var array<string, mixed> $sanitized */
			$sanitized = PlainData::sanitizeArray($this->pendingDisplay, static::class . '.display');

			return $sanitized;
		}

		return null;
	}
}
