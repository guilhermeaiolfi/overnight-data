<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use LogicException;
use ON\Data\Definition\Internal\WidgetOptionsTrait;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Support\DefinitionNode;

/**
 * Base UI editor widget definition.
 */
abstract class AbstractInterface extends DefinitionNode implements InterfaceInterface
{
	use WidgetOptionsTrait;

	public function end(): UiDefinitionPlugin
	{
		$owner = $this->owner();
		if (! $owner instanceof UiDefinitionPlugin) {
			throw new LogicException(sprintf('Interface owner must be a %s.', UiDefinitionPlugin::class));
		}

		return $owner;
	}
}
