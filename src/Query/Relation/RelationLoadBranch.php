<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Schema\RepresentationSource;

final class RelationLoadBranch extends LoadBranch
{
	public function __construct(
		private readonly RelationRef $relationRef,
		private readonly LoadBranch $parent,
		private readonly LoaderInterface $loader,
	) {
		$this->parent->addChild($this);
	}

	public function getRelationRef(): RelationRef
	{
		return $this->relationRef;
	}

	/** Selected bindings on a structural step, including implicit identity fields. */
	public function sourceAt(RelationInterface $role): ?RepresentationSource
	{
		$path = $this->relationRef->getRelationPath();

		return $this->getRepresentationSchema()->getSource($path->isIntermediate($role) ? $role : []);
	}

	public function getProjectionLevel(): RelationRef
	{
		return $this->relationRef;
	}

	public function getParent(): LoadBranch
	{
		return $this->parent;
	}

	public function getLoader(): LoaderInterface
	{
		return $this->loader;
	}

	public function getCollection(): CollectionInterface
	{
		return $this->relationRef->getCollection();
	}

	public function isJoinedAttachment(): bool
	{
		return $this->hasQuery()
			&& $this->parent->hasQuery()
			&& $this->getQuery() === $this->parent->getQuery();
	}

	public function returnsMany(): bool
	{
		return $this->relationRef->getDefinition()->getCardinality()->isMany();
	}
}
