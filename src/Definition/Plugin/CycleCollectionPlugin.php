<?php

declare(strict_types=1);

namespace ON\Data\Definition\Plugin;

use stdClass;

/**
 * Structurally read-only Cycle ORM bridge metadata for a collection (entity, repository, mapper, scope).
 *
 * Unused by ON\Data Session persistence, query loading, and command execution.
 */
class CycleCollectionPlugin extends DefinitionPlugin
{
	protected string $entity = stdClass::class;

	protected ?string $scope = null;

	protected ?string $repository = null;

	protected ?string $mapper = null;

	protected function exportState(): array
	{
		return [
			'entity' => $this->entity,
			'scope' => $this->scope,
			'repository' => $this->repository,
			'mapper' => $this->mapper,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (isset($state['entity']) && is_string($state['entity'])) {
			$this->entity = $state['entity'];
		}

		$this->scope = isset($state['scope']) && is_string($state['scope']) ? $state['scope'] : null;
		$this->repository = isset($state['repository']) && is_string($state['repository']) ? $state['repository'] : null;
		$this->mapper = isset($state['mapper']) && is_string($state['mapper']) ? $state['mapper'] : null;
	}

	public function getEntity(): string
	{
		return $this->entity;
	}

	public function getScope(): ?string
	{
		return $this->scope;
	}

	public function getRepository(): ?string
	{
		return $this->repository;
	}

	public function getMapper(): ?string
	{
		return $this->mapper;
	}
}
