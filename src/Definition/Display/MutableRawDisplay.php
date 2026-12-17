<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\MutableDefinitionInterface;

/**
 * Mutable authoring raw display widget. Builds into read-only {@see RawDisplay}.
 */
class MutableRawDisplay extends RawDisplay implements MutableDefinitionInterface
{
	use MutableDisplayTrait;

	protected function defaultRuntimeClass(): string
	{
		return RawDisplay::class;
	}
}
