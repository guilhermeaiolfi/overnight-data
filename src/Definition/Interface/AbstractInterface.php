<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Support\DefinitionNode;

/**
 * Structurally read-only base class for editor interface widget definitions.
 */
abstract class AbstractInterface extends DefinitionNode implements InterfaceInterface
{
	public function getOptions(): array
	{
		$properties = $this->exportState();
		unset($properties['runtimeClass']);

		foreach ($properties as $key => $value) {
			if ($value === null) {
				unset($properties[$key]);
			}
		}

		return $properties;
	}
}
