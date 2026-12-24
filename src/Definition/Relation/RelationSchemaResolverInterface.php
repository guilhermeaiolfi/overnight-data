<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

interface RelationSchemaResolverInterface
{
	public function isDynamic(): bool;

	/** @param array<string, mixed> $sourceValues Logical values available on the source. */
	public function resolveSchema(array $sourceValues = []): RelationSchema;
}
