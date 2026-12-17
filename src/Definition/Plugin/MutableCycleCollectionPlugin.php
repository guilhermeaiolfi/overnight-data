<?php

declare(strict_types=1);

namespace ON\Data\Definition\Plugin;

use ON\Data\Definition\MutableDefinitionInterface;

/**
 * Mutable authoring Cycle ORM bridge metadata plugin. Builds into read-only {@see CycleCollectionPlugin}.
 */
class MutableCycleCollectionPlugin extends CycleCollectionPlugin implements MutableDefinitionInterface
{
	use MutablePluginTrait;

	public function entity(string $entity): static
	{
		$this->entity = $entity;

		return $this;
	}

	public function scope(?string $scope): static
	{
		$this->scope = $scope;

		return $this;
	}

	public function repository(?string $repository): static
	{
		$this->repository = $repository;

		return $this;
	}

	public function mapper(?string $mapper): static
	{
		$this->mapper = $mapper;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return CycleCollectionPlugin::class;
	}
}
