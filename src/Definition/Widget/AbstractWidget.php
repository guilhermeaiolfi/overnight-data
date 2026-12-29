<?php

declare(strict_types=1);

namespace ON\Data\Definition\Widget;

use LogicException;
use ON\Data\Definition\DefinitionNode;
use ON\Data\Definition\Internal\WidgetOptionsTrait;
use ON\Data\Definition\Plugin\UiPlugin;

/**
 * Base UI editor widget definition.
 */
abstract class AbstractWidget extends DefinitionNode implements WidgetInterface
{
	use WidgetOptionsTrait;

	public function end(): UiPlugin
	{
		$owner = $this->owner();
		if (! $owner instanceof UiPlugin) {
			throw new LogicException(sprintf('Widget owner must be a %s.', UiPlugin::class));
		}

		return $owner;
	}
}
