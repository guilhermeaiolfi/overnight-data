<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

interface RelationSchemaResolverInterface
{
	/**
	 * All logical inputs that determine the link. An empty list means the
	 * schema is fixed. Include an inner key here if it affects resolution.
	 * @return list<string>
	 */
	public function getResolverFields(): array;

	/**
	 * Return a link with compatible storage keys. Validate declared targets during
	 * the build. The resolver guarantees compatibility for targets known only at runtime.
	 *
	 * @param array<string, mixed> $sourceValues Non-null values for the declared inputs.
	 */
	public function resolveSchema(array $sourceValues = []): RelationSchema;
}
