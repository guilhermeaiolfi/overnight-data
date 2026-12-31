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
	 * Paired fields must have the same declared type. Validate known targets
	 * during the build. The resolver guarantees this for runtime-only targets.
	 *
	 * @param array<string, mixed> $sourceValues Non-null values for the declared inputs.
	 */
	public function resolveSchema(array $sourceValues = []): RelationSchema;
}
