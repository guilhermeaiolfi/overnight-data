<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationPath;
use ON\Data\Schema\Exception\InvalidSchemaException;

final class RepresentationRelationSchema implements RepresentationNode
{
	/** @param list<string> $deferredPaths */
	public function __construct(
		private string $path,
		private CollectionInterface $ownerCollection,
		private string $relationName,
		private ?RepresentationSchema $relatedSchema,
		private bool $skipWhenMissing = false,
		private bool $requiresQueryConstraints = false,
		private bool $visible = true,
		private bool $hasScalarSelection = true,
		private ?RelationPath $relationPath = null,
		private array $deferredPaths = [],
	) {
		$ownerCollection->assertBuilt('RepresentationRelationSchema');
		if ($relationPath !== null && $relationPath->steps[0] !== $ownerCollection->getRelation($relationName)) {
			throw new InvalidSchemaException("Path does not belong to relation '{$relationName}'.");
		}

		if ($path === '') {
			throw new InvalidSchemaException('Representation relation schema path cannot be empty.');
		}

		if ($relationName === '') {
			throw new InvalidSchemaException('Representation relation schema relation name cannot be empty.');
		}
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
		return $this->ownerCollection->getRelations()->get($this->relationName);
	}

	public function getRelationPath(): RelationPath
	{
		return $this->relationPath ??= new RelationPath($this->getDefinition());
	}

	/** The record reached from the owner identifies each item when it differs from the destination. */
	public function getOccurrenceSourceKey(): ?string
	{
		$path = RepresentationSource::pathForStep($this->getRelationPath(), 0);

		return $path === [] ? null : $this->getRelatedSchema()->getSource($path)?->getPathKey();
	}

	public function hasFixedSchema(): bool
	{
		return $this->relatedSchema !== null;
	}

	/** @return list<string> Paths relative to the resolved destination. Empty selects its defaults. */
	public function getDeferredPaths(): array
	{
		return $this->deferredPaths;
	}

	public function getRelatedSchema(): RepresentationSchema
	{
		return $this->relatedSchema ?? throw new InvalidSchemaException("Relation '{$this->path}' has a row-dependent schema.");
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

	public function hasScalarSelection(): bool
	{
		return $this->hasScalarSelection;
	}
}
