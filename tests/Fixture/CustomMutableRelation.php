<?php

declare(strict_types=1);

namespace Tests\ON\Data\Fixture;

use ON\Data\Definition\MutableDefinitionInterface;
use ON\Data\Definition\Relation\BuildableRelationInterface;
use ON\Data\Definition\Relation\MutableRelationTrait;

final class CustomMutableRelation extends CustomRelation implements MutableDefinitionInterface, BuildableRelationInterface
{
	use MutableRelationTrait;

	protected function defaultRuntimeClass(): string
	{
		return CustomRelation::class;
	}
}
