<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationSource;

final class RelationLoadBranch extends LoadBranch
{
	private ?RelationLoadKnowledge $coverage = null;

	public function __construct(
		private readonly RelationRef $relationRef,
		private readonly LoadBranch $parent,
		private readonly LoaderInterface $loader,
	) {
		$this->parent->addChild($this);
	}

	/** A loader may report a different result for each owner, including empty lists. */
	public function setCoverage(RelationLoadKnowledge $coverage, ?ResultRecord $owner = null): void
	{
		if ($owner === null) {
			$this->coverage = $coverage;
		} else {
			$owner->coverage[$this->relationRef->getName()] = $coverage;
		}
	}

	public function coverage(ResultRecord $owner): RelationLoadKnowledge
	{
		$reported = $owner->coverage[$this->relationRef->getName()] ?? $this->coverage
			?? ($this->loader::FOLLOWS_KEYS ? RelationLoadKnowledge::Full : RelationLoadKnowledge::Unknown);

		return $reported === RelationLoadKnowledge::Full ? $this->relationRef->getLoadKnowledge() : $reported;
	}

	public function getRelationRef(): RelationRef
	{
		return $this->relationRef;
	}

	/** The structural source can identify an item even without selected fields. */
	public function sourceAt(RelationInterface $role): ?RepresentationSource
	{
		$path = $this->relationRef->getRelationPath();

		return $this->getRepresentationSchema()->getSource($path->sourcePath($role));
	}

	/** Keep the expression results of this SQL row with its identified item. */
	public function occurrence(ResultRecord $target, RepresentationSource $source, array $values, array $row): ResultOccurrence
	{
		$key = KeyEncoder::extractTuple($source->getCollection()->getPrimaryKey(), $values);
		if ($key === null) {
			throw new LogicException('An occurrence requires its complete source identity.');
		}

		return new ResultOccurrence(
			$target,
			KeyEncoder::encodeTuple($key),
			[$source->getPathKey() => $values],
			$this->getFetchMapping()->itemExpressions($this, $row),
		);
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
