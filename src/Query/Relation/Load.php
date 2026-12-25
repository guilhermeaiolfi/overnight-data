<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Definition\Relation\RelationSchemaResolverInterface;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RelationLoadKnowledge;

final class Load extends LoadBranch
{
	private ?RelationLoadKnowledge $coverage = null;

	public readonly ?self $next;
	public readonly self $first;
	public readonly self $result;
	public readonly ?RelationSchema $link;
	public readonly string $sourceKey;

	/** @internal Build the resolved links of a single selected path. */
	public function __construct(
		public readonly RelationRef $selection,
		LoadBranch $parent,
		private readonly LoaderInterface $loader,
		public readonly LoadSql $sql,
		public readonly int $step = 0,
	) {
		parent::__construct($parent->store, $parent);
		$parent->addChild($this);
		$path = $selection->getRelationPath();
		$this->first = $step === 0 ? $this : $parent->first;
		$this->link = $path->fixedStep($step);
		$this->sourceKey = FieldNode::sourcePathKey($path->sourcePath($this->getRelation()));
		$next = $path->steps[$step + 1] ?? null;
		$this->next = $next === null ? null : new self(
			$selection,
			$this,
			$selection->getQuery()->resolveLoader($selection, $next),
			$sql,
			$step + 1,
		);
		$this->result = $this->next?->result ?? $this;
	}

	public function keys(): RelationKeyPairing
	{
		return $this->link?->keys ?? $this->selection->getRelationPath()->ownerKeyPairing();
	}

	/** @var array<int, RelationLoadKnowledge> */
	private array $ownerCoverage = [];

	/** @var array<int, array<int, ResultRecord>> */
	private array $matches = [];

	/** @var array<int, array<string, mixed>> */
	private array $expressions = [];

	/** @internal */
	public function captureExpressions(ResultRecord $record, array $row): void
	{
		$values = $this->getFetchMapping()->itemExpressions($this->result, $row);
		if ($values !== []) {
			$this->expressions[spl_object_id($record)] ??= $values;
		}
	}

	/** Fold the ordered links only when the public projection needs them. */
	public function members(ResultRecord $owner): ResultRecord|ResultOccurrence|array|null
	{
		$items = [];
		if ($this->first->next === null) {
			$items = $this->matches[spl_object_id($owner)] ?? [];
		} else {
			$this->first->collect($owner, $items);
		}

		return $this->returnsMany() ? array_values($items) : (reset($items) ?: null);
	}

	private function collect(ResultRecord $owner, array &$items, array $sources = [], ?string $identity = null, array $expressions = []): void
	{
		foreach ($this->matches[spl_object_id($owner)] ?? [] as $id => $record) {
			if ($this->next === null) {
				$items[$identity ?? $id] = $identity === null ? $record : new ResultOccurrence($record, $identity, $sources, $expressions);

				continue;
			}

			if (! $this->getCollection()->hasPrimaryKey()) {
				$this->next->collect($record, $items, $sources, $identity, $expressions);

				continue;
			}
			$this->next->collect(
				$record,
				$items,
				$sources + [$this->sourceKey => $record->values()],
				($identity ?? '') . '/' . $id,
				$expressions + ($this->expressions[$id] ?? []),
			);
		}
	}

	/** @var array<string, RelationSchema> */
	private array $resolved = [];

	/** Resolve once per distinct discriminator tuple, retaining canonical PHP types. */
	public function resolve(ResultRecord $owner): ?RelationSchema
	{
		if (! $this->parent->contains($owner)) {
			throw new RelationLoaderException("Foreign owner for '{$this->label()}'.");
		}
		$role = $this->getRelation();
		if ($this->link !== null || ! $role instanceof RelationSchemaResolverInterface) {
			return $this->link;
		}
		$fields = $role->getResolverFields();
		$tuple = KeyEncoder::extractTuple($fields, $owner->fields());
		if ($tuple === null) {
			return null;
		}

		return $this->resolved[serialize($tuple)] ??= $this->selection->getRelationPath()->resolveStep($this->step, array_combine($fields, $tuple));
	}

	/** @internal Validate each oriented link before recording it. */
	public function attach(ResultRecord $owner, ResultRecord $target): void
	{
		$name = $this->selection->getName();
		$link = $this->resolve($owner);
		if (! $this->owns($target, $link?->target ?? $this->getCollection())) {
			throw new RelationLoaderException("Foreign target for '{$name}'.");
		}
		if ($link !== null) {
			$this->assertMatch($link->keys, $owner->fields(), $target->fields());
		}
		$id = spl_object_id($target);
		$ownerId = spl_object_id($owner);
		if (isset($this->matches[$ownerId][$id])) {
			return;
		}
		$many = $this->step === 0 ? $this->returnsMany() : $this->getRelation()->getCardinality()->isMany();
		if (! $many && isset($this->matches[$ownerId])) {
			throw new RelationLoaderException("Multiple records match singular relation '{$name}'.");
		}
		$this->matches[$ownerId][$id] = $this->register($target);
	}

	private function assertMatch(RelationKeyPairing $keys, array $left, array $right): void
	{
		$a = KeyEncoder::extractTuple($keys->getLeftFields(), $left);
		$b = KeyEncoder::extractTuple($keys->getRightFields(), $right);
		if ($a === null || $b === null || KeyEncoder::encodeTuple($a) !== KeyEncoder::encodeTuple($b)) {
			throw new RelationLoaderException("Mismatched link for '{$this->selection->getName()}'.");
		}
	}

	/** A loader may report a different result for each owner, including empty lists. */
	public function setCoverage(RelationLoadKnowledge $coverage, ?ResultRecord $owner = null): void
	{
		if ($owner === null) {
			$this->coverage = $coverage;
		} else {
			if (! $this->parent->contains($owner)) {
				throw new RelationLoaderException("Foreign owner for '{$this->label()}'.");
			}
			$this->ownerCoverage[spl_object_id($owner)] = $coverage;
		}
	}

	public function coverage(ResultRecord $owner): RelationLoadKnowledge
	{
		$reported = $this->ownerCoverage[spl_object_id($owner)] ?? $this->coverage
			?? ($this->loader::FOLLOWS_KEYS ? RelationLoadKnowledge::Full : RelationLoadKnowledge::Unknown);

		return $reported === RelationLoadKnowledge::Full ? $this->selection->getLoadKnowledge() : $reported;
	}

	public function getRelation(): RelationInterface
	{
		return $this->selection->getRelationPath()->steps[$this->step];
	}

	public function getProjectionLevel(): RelationRef
	{
		return $this->selection;
	}

	public function getLoader(): LoaderInterface
	{
		return $this->loader;
	}

	public function getCollection(): CollectionInterface
	{
		return $this->link?->target ?? $this->selection->getCollection();
	}

	public function isJoinedAttachment(): bool
	{
		return $this->hasQuery()
			&& $this->parent->hasQuery()
			&& $this->getQuery() === $this->parent->getQuery();
	}

	public function returnsMany(): bool
	{
		return $this->selection->getDefinition()->getCardinality()->isMany();
	}
}
