<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Collection\MutableCollection;
use ON\Data\Definition\Exception\DefinitionNameConflictException;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Internal\DefinitionFactory;

/**
 * Mutable authoring relation map owned by {@see MutableCollection}.
 */
final class MutableRelationMap extends RelationMap
{
	/**
	 * @param class-string<RelationInterface> $class
	 */
	public function createOrReturn(string $name, string $class): RelationInterface
	{
		if ($this->parent->hasField($name)) {
			throw new DefinitionNameConflictException(
				sprintf(
					"Definition '%s' member name '%s' is already used by a field. Field and relation member names must be unique within a collection.",
					$this->parent->getName(),
					$name
				)
			);
		}

		if ($this->has($name)) {
			$relation = $this->get($name);
			if ($relation::class !== $class) {
				throw new InvalidDefinitionClassException(
					sprintf("Cannot redefine relation '%s' with class '%s'; stored class is '%s'.", $name, $class, $relation::class)
				);
			}

			return $relation;
		}

		$relation = DefinitionFactory::createAuthoring($this->parent, $name, $class, RelationInterface::class, 'relation');
		$this->relations[$name] = $relation;

		return $relation;
	}

	protected function restoreRelation(string $name, array $entry): RelationInterface
	{
		return DefinitionFactory::restoreAuthoring($this->parent, $name, $entry, RelationInterface::class, 'relation');
	}
}
