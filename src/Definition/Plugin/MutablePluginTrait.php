<?php

declare(strict_types=1);

namespace ON\Data\Definition\Plugin;

use Exception;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Support\DefinitionNode;

/**
 * Shared authoring contract for mutable plugin subclasses.
 */
trait MutablePluginTrait
{
	public function end(): DefinitionNode
	{
		$owner = $this->owner();
		if (! $owner instanceof DefinitionNode) {
			throw new Exception('Plugin owner is invalid.');
		}

		return $owner;
	}

	/**
	 * @return class-string<DefinitionPlugin>
	 */
	public function getRuntimeClass(): string
	{
		$class = $this->defaultRuntimeClass();
		DefinitionFactory::assertRuntimeClass($class, DefinitionPlugin::class, 'plugin');

		return $class;
	}

	/**
	 * @return class-string<DefinitionPlugin>
	 */
	abstract protected function defaultRuntimeClass(): string;
}
