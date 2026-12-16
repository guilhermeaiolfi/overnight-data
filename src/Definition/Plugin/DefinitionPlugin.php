<?php

declare(strict_types=1);

namespace ON\Data\Definition\Plugin;

use Exception;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Support\DefinitionNode;

/**
 * Object-owned definition plugin. {@see DefinitionNode::extend()} creates the
 * plugin in place on the host, the same way display/interface widgets are created.
 *
 * One-value plugins can store that payload with {@see value()} / {@see getValue()},
 * including {@see DefinitionNode::extend()} with a second argument.
 */
abstract class DefinitionPlugin extends DefinitionNode
{
	private mixed $value = null;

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

	public function value(mixed $value): static
	{
		$this->assertMutable('value');
		$this->value = PlainData::sanitize($value, static::class . '.value');

		return $this;
	}

	public function getValue(): mixed
	{
		return $this->value;
	}

	public function end(): DefinitionNode
	{
		$owner = $this->owner();
		if (! $owner instanceof DefinitionNode) {
			throw new Exception('Plugin owner is invalid.');
		}

		return $owner;
	}
}
