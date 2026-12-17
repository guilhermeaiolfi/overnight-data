<?php

declare(strict_types=1);

namespace ON\Data\Definition\Plugin;

use LogicException;
use ON\Data\Definition\Collection\Collection;
use stdClass;

/**
 * Cycle ORM bridge metadata for a collection (entity, repository, mapper, scope).
 *
 * Unused by ON\Data Session persistence, query loading, and command execution.
 *
 * @extends DefinitionPlugin<Collection>
 */
final class CycleCollectionPlugin extends DefinitionPlugin
{
	public function entity(string $entity): static
	{
		return $this->set('entity', $entity);
	}

	public function getEntity(): string
	{
		return $this->getString('entity', stdClass::class);
	}

	public function scope(?string $scope): static
	{
		return $this->set('scope', $scope);
	}

	public function getScope(): ?string
	{
		return $this->getNullableString('scope');
	}

	public function repository(?string $repository): static
	{
		return $this->set('repository', $repository);
	}

	public function getRepository(): ?string
	{
		return $this->getNullableString('repository');
	}

	public function mapper(?string $mapper): static
	{
		return $this->set('mapper', $mapper);
	}

	public function getMapper(): ?string
	{
		return $this->getNullableString('mapper');
	}

	public function end(): Collection
	{
		$owner = $this->owner();
		if (! $owner instanceof Collection) {
			throw new LogicException(sprintf('Cycle plugin owner must be a %s.', Collection::class));
		}

		return $owner;
	}
}
