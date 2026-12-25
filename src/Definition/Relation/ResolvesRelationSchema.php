<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

trait ResolvesRelationSchema
{
	private ?RelationSchema $schema = null;

	public function getResolverFields(): array
	{
		return [];
	}

	public function isDynamic(): bool
	{
		return false;
	}

	/** @param array<string, mixed> $sourceValues */
	final public function resolveSchema(array $sourceValues = []): RelationSchema
	{
		if ($this->isDynamic()) {
			return $this->createSchema($sourceValues);
		}

		return $this->isBuilt()
			? ($this->schema ??= $this->createSchema([]))
			: $this->createSchema([]);
	}

	/** @param array<string, mixed> $sourceValues */
	abstract protected function createSchema(array $sourceValues): RelationSchema;
}
