<?php

declare(strict_types=1);

namespace ON\Data\Schema;

/** A presentation value on the current record level (field, expression, computed, or nested object). */
interface ValueNodeInterface extends RepresentationNodeInterface
{
	public function isPublic(): bool;

	public function requiresAssembly(): bool;

	/**
	 * Direct logical field dependencies of this value.
	 * Containers return empty; their children declare their own dependencies.
	 *
	 * @return iterable<FieldNode>
	 */
	public function inputFields(): iterable;
}
