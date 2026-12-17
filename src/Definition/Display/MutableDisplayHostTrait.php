<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\MutableDefinitionInterface;
use ON\Data\Definition\Plugin\MutableUiDefinitionPlugin;

/**
 * Mutable authoring display widget creation for {@see MutableUiDefinitionPlugin}.
 */
trait MutableDisplayHostTrait
{
	/**
	 * @template T of DisplayInterface&MutableDefinitionInterface
	 * @param class-string<T> $type
	 * @return T
	 */
	public function display(string $type = MutableRawDisplay::class): DisplayInterface
	{
		if ($this->display !== null || $this->pendingDisplay !== null) {
			$display = $this->getDisplay();
			if ($display === null || $display::class !== $type) {
				throw new InvalidDefinitionClassException(sprintf('Invalid display class "%s".', $type));
			}

			/** @var T $display */
			return $display;
		}

		$display = DefinitionFactory::createAuthoringDisplay($this, 'display', $type);
		$this->display = $display;

		return $display;
	}
}
