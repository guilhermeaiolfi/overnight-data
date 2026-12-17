<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\Internal\PlainData;
use ON\Data\Support\DefinitionNode;

/**
 * Structurally read-only base class for display widget definitions.
 */
class RawDisplay extends DefinitionNode implements DisplayInterface
{
	protected string $type = '';

	protected function exportState(): array
	{
		return [
			'type' => $this->type,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('type', $state)) {
			$this->type = PlainData::requireString($state, 'type', static::class);
		}
	}

	public function getType(): string
	{
		return $this->type;
	}

	public function getOptions(): array
	{
		$properties = $this->exportState();
		unset($properties['type'], $properties['runtimeClass']);

		foreach ($properties as $key => $value) {
			if ($value === null) {
				unset($properties[$key]);
			}
		}

		return $properties;
	}
}
