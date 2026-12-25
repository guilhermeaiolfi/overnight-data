<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Schema\Exception\InvalidSchemaException;

final class RelationNode extends AbstractRelationNode
{
	public function __construct(
		string $path,
		CollectionInterface $ownerCollection,
		string $relationName,
		private RepresentationSchema $relatedSchema,
		bool $skipWhenMissing = false,
		bool $requiresQueryConstraints = false,
		bool $visible = true,
		private bool $hasScalarSelection = true,
		?RelationInterface $origin = null,
	) {
		parent::__construct($path, $ownerCollection, $relationName, $skipWhenMissing, $requiresQueryConstraints, $visible, $origin);

		if ($this->getRelationPath()->destination === null) {
			throw new InvalidSchemaException("Relation '{$path}' has a row-dependent target and requires DeferredRelationNode.");
		}
	}

	/** The record reached from the owner identifies each item when it differs from the destination. */
	public function getOccurrenceSource(): ?RepresentationSource
	{
		return $this->relatedSchema->getRepresentedPath() !== []
			? $this->relatedSchema->getSource([]) : null;
	}

	public function getRelatedSchema(): RepresentationSchema
	{
		return $this->relatedSchema;
	}

	public function hasScalarSelection(): bool
	{
		return $this->hasScalarSelection;
	}
}
