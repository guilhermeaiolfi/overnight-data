<?php

declare(strict_types=1);

namespace ON\Data\Definition\Plugin;

use ON\Data\Definition\Display\MutableDisplayHostTrait;
use ON\Data\Definition\Interface\MutableInterfaceHostTrait;
use ON\Data\Definition\MutableDefinitionInterface;

/**
 * Mutable authoring UI widget plugin. Builds into read-only {@see UiDefinitionPlugin}.
 */
class MutableUiDefinitionPlugin extends UiDefinitionPlugin implements MutableDefinitionInterface
{
	use MutablePluginTrait;
	use MutableDisplayHostTrait;
	use MutableInterfaceHostTrait;

	protected function defaultRuntimeClass(): string
	{
		return UiDefinitionPlugin::class;
	}
}
