<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\MutableDefinitionInterface;

/**
 * Generic mutable authoring relation for custom read-only {@see AbstractRelation} subclasses
 * configured via {@see runtimeClass()}.
 */
class MutableRelation extends AbstractRelation implements MutableDefinitionInterface, BuildableRelationInterface
{
	use MutableRelationTrait;

	protected function defaultRuntimeClass(): string
	{
		throw new InvalidDefinitionClassException(sprintf(
			'Relation "%s" (%s) requires ->runtimeClass(...) to specify a concrete read-only runtime relation class.',
			$this->getName(),
			static::class,
		));
	}
}
