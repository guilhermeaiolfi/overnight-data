<?php

declare(strict_types=1);

namespace ON\Data\Definition\Plugin;

use Exception;
use ON\Data\Definition\DefinitionNode;

/**
 * Extends a collection, field, or relation with additional plain-data configuration.
 *
 * Subclasses may store custom configuration through {@see set()} and {@see get()}
 * without implementing custom export or hydration hooks.
 *
 * @template THost of DefinitionNode = DefinitionNode
 */
abstract class DefinitionPlugin extends DefinitionNode
{
	public function value(mixed $value): static
	{
		return $this->set('value', $value);
	}

	public function getValue(): mixed
	{
		return $this->get('value');
	}

	/**
	 * @return THost
	 */
	public function end(): DefinitionNode
	{
		$owner = $this->owner();
		if (! $owner instanceof DefinitionNode) {
			throw new Exception('Plugin owner is invalid.');
		}

		/** @var THost $owner */
		return $owner;
	}
}
