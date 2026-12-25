<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

interface RelationSchemaResolverInterface
{
	public function isDynamic(): bool;

	/** @return list<string> Additional logical source fields needed to resolve the schema. */
	public function getResolverFields(): array;

	/** @param array<string, mixed> $sourceValues Logical values available on the source. */
	public function resolveSchema(array $sourceValues = []): RelationSchema;
}
