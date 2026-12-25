<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Exception\RelationException;

trait ResolvesRelationSchema
{
	private ?RelationSchema $schema = null;

	public function getResolverFields(): array
	{
		return [];
	}

	/** @param array<string, mixed> $sourceValues */
	final public function resolveSchema(array $sourceValues = []): RelationSchema
	{
		$fields = $this->getResolverFields();
		if ($fields !== []) {
			$inputs = [];
			foreach ($fields as $field) {
				$inputs[$field] = $sourceValues[$field] ?? throw new RelationException("Relation '{$this->getName()}' requires non-null resolver field '{$field}'.");
			}

			return $this->createSchema($inputs);
		}

		return $this->isBuilt()
			? ($this->schema ??= $this->createSchema([]))
			: $this->createSchema([]);
	}

	/** @param array<string, mixed> $sourceValues */
	abstract protected function createSchema(array $sourceValues): RelationSchema;
}
