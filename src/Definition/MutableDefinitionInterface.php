<?php

declare(strict_types=1);

namespace ON\Data\Definition;

use ON\Data\Support\DefinitionNode;

/**
 * Marker and runtime-target contract implemented by mutable authoring definition nodes.
 *
 * Authoring subclasses extend their read-only runtime base class to share typed state
 * and getters while adding fluent mutators. During {@see Definitions::build()}, every
 * mutable node exports itself as its read-only runtime class; {@see Registry} never
 * hydrates classes implementing this interface.
 */
interface MutableDefinitionInterface
{
	/**
	 * Concrete read-only runtime class produced when building into a {@see Registry}.
	 *
	 * @return class-string<DefinitionNode>
	 */
	public function getRuntimeClass(): string;
}
