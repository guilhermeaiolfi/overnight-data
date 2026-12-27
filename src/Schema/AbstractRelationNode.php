<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationPath;
use ON\Data\Definition\Relation\ResolvedMember;
use ON\Data\Schema\Exception\InvalidSchemaException;

abstract class AbstractRelationNode implements RepresentationNodeInterface
{
	/** @var non-empty-list<RelationInterface> */
	private readonly array $sourceLinks;

	public function __construct(
		private string $path,
		private CollectionInterface $ownerCollection,
		private string $relationName,
		private bool $skipWhenMissing = false,
		private bool $requiresQueryConstraints = false,
		private bool $visible = true,
		?RelationInterface $origin = null,
	) {
		$ownerCollection->assertBuilt(static::class);

		if ($path === '') {
			throw new InvalidSchemaException('Representation relation schema path cannot be empty.');
		}

		if ($relationName === '') {
			throw new InvalidSchemaException('Representation relation schema relation name cannot be empty.');
		}

		$result = ($origin ?? $ownerCollection)->resolveMember($relationName);
		if (! $result instanceof ResolvedMember || ! $result->member instanceof RelationInterface) {
			throw new InvalidSchemaException("Unknown relation '{$relationName}' on '{$ownerCollection->getName()}'.");
		}

		$this->sourceLinks = [...$result->via, $result->member];
	}

	public function getPath(): string
	{
		return $this->path;
	}

	public function getOwnerCollection(): CollectionInterface
	{
		return $this->ownerCollection;
	}

	public function getOwnerCollectionName(): string
	{
		return $this->ownerCollection->getName();
	}

	public function getRelationName(): string
	{
		return $this->relationName;
	}

	public function getDefinition(): RelationInterface
	{
		return $this->sourceLinks[array_key_last($this->sourceLinks)];
	}

	/** @return non-empty-list<RelationInterface> Links to the first record of the child, relative to the current item. */
	public function getSourceLinks(): array
	{
		return $this->sourceLinks;
	}

	/** @return list<string> */
	public function getSourcePath(): array
	{
		$path = RelationPath::names($this->getSourceLinks());
		$path[array_key_last($path)] = $this->path;

		return $path;
	}

	public function getRelationPath(): RelationPath
	{
		return $this->getDefinition()->getRelationPath();
	}

	public function getCardinality(): RelationCardinality
	{
		return $this->getDefinition()->getCardinality();
	}

	public function isMany(): bool
	{
		return $this->getCardinality()->isMany();
	}

	public function isSingle(): bool
	{
		return $this->getCardinality()->isSingle();
	}

	public function shouldSkipWhenMissing(): bool
	{
		return $this->skipWhenMissing;
	}

	/** Reopening this shape alone would lose a filter or pagination. */
	public function requiresQueryConstraints(): bool
	{
		return $this->requiresQueryConstraints;
	}

	public function isVisible(): bool
	{
		return $this->visible;
	}
}
