<?php

declare(strict_types=1);

namespace ON\Data\Definition\Plugin;

use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\MutableDefinitionInterface;
use ON\Data\Support\DefinitionNode;

/**
 * Structurally read-only base class for object-owned definition plugins.
 *
 * One-value plugins can simply extend this class with no extra code and be attached
 * during authoring via `$host->extend(MyPlugin::class, $value)`.
 *
 * Multi-property plugins pair a read-only {@see DefinitionPlugin} subclass with a
 * mutable authoring subclass implementing {@see MutableDefinitionInterface}
 * (using {@see MutablePluginTrait}).
 */
abstract class DefinitionPlugin extends DefinitionNode
{
	protected mixed $value = null;

	protected function exportState(): array
	{
		return [
			'value' => $this->value,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('value', $state)) {
			$this->value = PlainData::sanitize($state['value'], static::class . '.value');
		}
	}

	public function getValue(): mixed
	{
		return $this->value;
	}
}
