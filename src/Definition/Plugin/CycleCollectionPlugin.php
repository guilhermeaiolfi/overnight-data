<?php

declare(strict_types=1);

namespace ON\Data\Definition\Plugin;

use stdClass;

/**
 * Cycle ORM bridge metadata for a collection (entity, repository, mapper, scope).
 *
 * Unused by ON\Data Session persistence, query loading, and command execution.
 */
final class CycleCollectionPlugin extends DefinitionPlugin
{
	private string $entity = stdClass::class;

	private ?string $scope = null;

	private ?string $repository = null;

	private ?string $mapper = null;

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

	public function entity(string $entity): self
	{
		$this->assertMutable('entity');
		$this->entity = $entity;

		return $this;
	}

	public function getEntity(): string
	{
		return $this->entity;
	}

	public function scope(?string $scope): self
	{
		$this->assertMutable('scope');
		$this->scope = $scope;

		return $this;
	}

	public function getScope(): ?string
	{
		return $this->scope;
	}

	public function repository(?string $repository): self
	{
		$this->assertMutable('repository');
		$this->repository = $repository;

		return $this;
	}

	public function getRepository(): ?string
	{
		return $this->repository;
	}

	public function mapper(?string $mapper): self
	{
		$this->assertMutable('mapper');
		$this->mapper = $mapper;

		return $this;
	}

	public function getMapper(): ?string
	{
		return $this->mapper;
	}
}
