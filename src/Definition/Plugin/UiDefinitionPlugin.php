<?php

declare(strict_types=1);

namespace ON\Data\Definition\Plugin;

use ON\Data\Definition\Display\DisplayTrait;
use ON\Data\Definition\Interface\InterfaceTrait;

/**
 * Structurally read-only editor widget and list/read presentation for a field or relation.
 */
class UiDefinitionPlugin extends DefinitionPlugin
{
	use DisplayTrait;
	use InterfaceTrait;

	protected function exportState(): array
	{
		$state = [];

		$display = $this->exportDisplayState();
		if ($display !== null) {
			$state['display'] = $display;
		}

		$interface = $this->exportInterfaceState();
		if ($interface !== null) {
			$state['interface'] = $interface;
		}

		return $state;
	}

	protected function exportRuntimeState(): array
	{
		$state = [];

		$display = $this->exportRuntimeDisplayState();
		if ($display !== null) {
			$state['display'] = $display;
		}

		$interface = $this->exportRuntimeInterfaceState();
		if ($interface !== null) {
			$state['interface'] = $interface;
		}

		return $state;
	}

	protected function hydrateState(array $state): void
	{
		$this->hydrateDisplayState($state);
		$this->hydrateInterfaceState($state);
	}
}
