<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Schema\FieldNode;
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
		parent::__construct($parent->batch);
		$this->parent->addChild($this);
	}

	/** @var array<int, RelationLoadKnowledge> */
	private array $ownerCoverage = [];

	/** @var array<int, array<int|string, ResultRecord|ResultOccurrence>> */
	private array $matches = [];

	public function members(ResultRecord $owner): ResultRecord|ResultOccurrence|array|null
	{
		$matches = $this->matches[spl_object_id($owner)] ?? [];

		return $this->returnsMany() ? array_values($matches) : (reset($matches) ?: null);
	}

	/** Validate the entire oriented path before publishing a placement. */
	public function attach(ResultRecord $owner, ResultRecord|ResultOccurrence $item, array $unkeyed = [], ?RelationSchema $resolved = null): void
	{
		$name = $this->relationRef->getName();
		if (! $this->parent->contains($owner)) {
			throw new RelationLoaderException("Foreign owner for '{$name}'.");
		}
		$target = $item instanceof ResultOccurrence ? $item->target : $item;
		$path = $this->relationRef->getRelationPath();
		if ($path->destination !== null && ! $this->contains($target)) {
			throw new RelationLoaderException("Foreign target for '{$name}'.");
		}
		$left = $owner->values();
		foreach ($path->steps as $i => $role) {
			$link = $path->destination === null ? $resolved ?? throw new RelationLoaderException('Missing resolved link.') : $path->fixedStep($i);
			if ($link === null) {
				continue;
			}
			$right = $target->values();
			if ($path->isIntermediate($role)) {
				$key = FieldNode::sourcePathKey($path->sourcePath($role));
				$right = $item instanceof ResultOccurrence ? $item->sources[$key] : $unkeyed;
				if ($link->target->hasPrimaryKey()) {
					$id = KeyEncoder::extractTuple($link->target->getPrimaryKey(), $right);
					if (! $item instanceof ResultOccurrence || $id === null || $item->identity !== KeyEncoder::encodeTuple($id)) {
						throw new RelationLoaderException("Invalid item identity for '{$name}'.");
					}
					$this->batch->add($link->target, $right);
				}
			}
			$this->assertMatch($link->keys, $left, $right);
			$left = $right;
		}

		$id = $item instanceof ResultOccurrence ? $item->identity : spl_object_id($item);
		$ownerId = spl_object_id($owner);
		if (isset($this->matches[$ownerId][$id])) {
			return;
		}
		if (! $this->returnsMany() && isset($this->matches[$ownerId])) {
			throw new RelationLoaderException("Multiple records match singular relation '{$name}'.");
		}
		$this->matches[$ownerId][$id] = $item;
	}

	private function assertMatch(RelationKeyPairing $keys, array $left, array $right): void
	{
		$a = KeyEncoder::extractTuple($keys->getLeftFields(), $left);
		$b = KeyEncoder::extractTuple($keys->getRightFields(), $right);
		if ($a === null || $b === null || KeyEncoder::encodeTuple($a) !== KeyEncoder::encodeTuple($b)) {
			throw new RelationLoaderException("Mismatched link for '{$this->relationRef->getName()}'.");
		}
	}

	/** A loader may report a different result for each owner, including empty lists. */
	public function setCoverage(RelationLoadKnowledge $coverage, ?ResultRecord $owner = null): void
	{
		if ($owner === null) {
			$this->coverage = $coverage;
		} else {
			$this->ownerCoverage[spl_object_id($owner)] = $coverage;
		}
	}

	public function coverage(ResultRecord $owner): RelationLoadKnowledge
	{
		$reported = $this->ownerCoverage[spl_object_id($owner)] ?? $this->coverage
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
