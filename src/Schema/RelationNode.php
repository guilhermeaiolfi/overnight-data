<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationPath;
use ON\Data\Definition\Relation\ResolvedMember;
use ON\Data\Schema\Exception\InvalidSchemaException;

final class RelationNode implements RepresentationNode
{
	/** @var non-empty-list<RelationInterface> */
	private readonly array $sourceLinks;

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
		private array $deferredPaths = [],
		?RelationInterface $origin = null,
	) {
		$ownerCollection->assertBuilt('RelationNode');

		if ($path === '') {
			throw new InvalidSchemaException('Representation relation schema path cannot be empty.');
		}

		if ($relationName === '') {
			throw new InvalidSchemaException('Representation relation schema relation name cannot be empty.');
		}
		$result = ResolvedMember::resolve($origin ?? $ownerCollection, $relationName);
		if (! $result instanceof ResolvedMember || ! $result->member instanceof RelationInterface) {
			throw new InvalidSchemaException("Unknown relation '{$relationName}' on '{$ownerCollection->getName()}'.");
		}
		$this->sourceLinks = [...$result->via, $result->member];
		if ($relatedSchema === null && $this->getRelationPath()->destination !== null) {
			throw new InvalidSchemaException("Relation '{$path}' requires a destination schema.");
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
		return $this->sourceLinks[array_key_last($this->sourceLinks)];
	}

	/** @return list<RelationInterface> Links to the first record of the child, relative to the current item. */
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

	/** The record reached from the owner identifies each item when it differs from the destination. */
	public function getOccurrenceSource(): ?RepresentationSource
	{
		return $this->relatedSchema !== null && $this->relatedSchema->getRepresentedPath() !== []
			? $this->relatedSchema->getSource([]) : null;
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
