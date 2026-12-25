<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use Closure;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\FixedTargetRelationInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Definition\Relation\RelationSchemaResolverInterface;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Query\Relation\Loader\MatchesByKey;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RelationLoadKnowledge;

final class Load extends LoadBranch
{
	private ?RelationLoadKnowledge $coverage = null;

	/** Coverage of the underlying key slice is independent of public membership. */
	private ?RelationLoadKnowledge $sliceCoverage = null;

	public function observeSlices(RelationLoadKnowledge $coverage): void
	{
		$this->sliceCoverage = $coverage === RelationLoadKnowledge::Full ? $this->selection->getLoadKnowledge() : $coverage;
	}

	/** @internal */
	public function sliceCoverage(): ?RelationLoadKnowledge
	{
		return $this->sliceCoverage;
	}

	public readonly LoadStore $store;
	public readonly ?self $next;
	public readonly self $first;
	public readonly self $result;
	public readonly ?RelationSchema $link;
	public readonly ?RelationKeyPairing $pairing;
	public readonly string $sourceKey;

	/** @internal Build the resolved links of a single selected path. */
	public function __construct(
		public readonly RelationRef $selection,
		LoadBranch $parent,
		private readonly LoaderInterface $loader,
		LoadRuntime $runtime,
		private readonly int $step = 0,
	) {
		parent::__construct($parent);
		$this->setFetchMapping($runtime->getFetchMapping());
		$this->store = new LoadStore($this, $runtime);
		$parent->addChild($this);
		$path = $selection->getRelationPath();
		$this->first = $step === 0 ? $this : $parent->first;
		$this->link = $path->fixedStep($step);
		$this->pairing = $this->link?->keys ?? $this->customPairing();
		$this->sourceKey = FieldNode::sourcePathKey($path->sourcePath($this->getRelation()));
		$next = $path->steps[$step + 1] ?? null;
		$this->next = $next === null ? null : new self(
			$selection,
			$this,
			$selection->getQuery()->resolveLoader($selection, $next),
			$runtime,
			$step + 1,
		);
		$this->result = $this->next?->result ?? $this;
	}

	/** @internal A deferred read or an independent statement must supply its own rows. */
	public function prepare(): ?Closure
	{
		$work = $this->loader->fetch($this);
		$this->expectsRows = $work !== null || ($this->hasSource() && ! $this->isJoinedAttachment());

		return $work;
	}

	/** Only the first loader applies the public selection's filters, ordering and strategy. */
	public function selectionOptions(): ?RelationRef
	{
		return $this === $this->first ? $this->selection : null;
	}

	public function keys(): RelationKeyPairing
	{
		return $this->pairing ?? throw new RelationLoaderException("Supply an explicit owner for {$this->label()} without a key pairing.");
	}

	/** @var array<int, RelationLoadKnowledge> */
	private array $ownerCoverage = [];

	/** @var array<int, array<int, ResultRecord>> */
	private array $matches = [];

	/** @var array<int, int> Number of parents already matched to each shared target. */
	private array $matchedCounts = [];

	/** @var array<int, array<string, mixed>> */
	private array $expressions = [];

	/** @internal */
	public function captureExpressions(ResultRecord $record, array $row): void
	{
		$values = $this->getFetchMapping()->itemExpressions($this->result, $row);
		if ($values !== []) {
			$id = spl_object_id($record);
			$this->expressions[$id] ??= [];
			ResultRecord::mergeValues($this->expressions[$id], $values);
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
				$key = $identity === null ? $id : $identity . '/' . $id;
				$items[$key] = $identity === null ? $record : new ResultOccurrence($record, (string) $key, $sources, $expressions);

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

	/** @internal An indexed lookup proves the pairing. Explicit bindings must prove it separately. */
	public function correlate(ResultRecord $target, array $owners): void
	{
		if ($owners !== []) {
			foreach ($owners as $owner) {
				$link = $this->resolve($owner);
				if ($link === null && $this->getRelation() instanceof RelationSchemaResolverInterface) {
					throw new RelationLoaderException("Unresolved destination for '{$this->label()}'.");
				}
				if (! $this->owns($target, $link?->target ?? $this->getCollection())) {
					throw new RelationLoaderException("Foreign target for '{$this->label()}'.");
				}
				$pairing = $link?->keys ?? $this->pairing;
				if ($pairing !== null) {
					$this->assertMatch($pairing, $owner->fields(), $target->fields());
				}
				$this->attach($owner, $target);
			}

			return;
		}
		if (! $this->owns($target, $this->getCollection())) {
			throw new RelationLoaderException("Foreign target for '{$this->label()}'.");
		}

		$keys = $this->keys();
		$tuple = KeyEncoder::extractTuple($keys->getRightFields(), $target->fields());
		if ($tuple === null) {
			return;
		}

		// The parent index only appends. A shared target can recur in every SQL chunk.
		$matches = $this->parent->findRecordsByKey($keys->getLeftFields(), $tuple);
		$count = count($matches);
		for ($i = $this->matchedCounts[$target->slot] ?? 0; $i < $count; ++$i) {
			$this->attach($matches[$i], $target);
		}
		if ($count > 1) {
			$this->matchedCounts[$target->slot] = $count;
		}
	}

	/** A custom fixed relation may have no structural schema, or no keys at all. */
	private function customPairing(): ?RelationKeyPairing
	{
		$role = $this->getRelation();
		if (! $role instanceof FixedTargetRelationInterface) {
			return null;
		}

		try {
			return $role->getKeyPairing();
		} catch (LogicException) {
			return null;
		}
	}

	private function attach(ResultRecord $owner, ResultRecord $target): void
	{
		$id = spl_object_id($target);
		$ownerId = spl_object_id($owner);
		if (isset($this->matches[$ownerId][$id])) {
			return;
		}
		$many = $this->getRelation()->getCardinality()->isMany();
		if (! $many && isset($this->matches[$ownerId])) {
			throw new RelationLoaderException("Multiple records match singular relation '{$this->label()}'.");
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
		$id = spl_object_id($owner);
		$reported = $this->ownerCoverage[$id] ?? $this->coverage
			?? ($this->loader instanceof MatchesByKey ? RelationLoadKnowledge::Full : RelationLoadKnowledge::Unknown);
		if ($reported !== RelationLoadKnowledge::Full) {
			return $reported;
		}
		if ($this->next !== null) {
			foreach ($this->matches[$id] ?? [] as $item) {
				$next = $this->next->coverage($item);
				if ($next !== RelationLoadKnowledge::Full) {
					return $next;
				}
			}
		}

		return $this->selection->getLoadKnowledge();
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

	/** @internal */
	public function consumeRows(): void
	{
		$this->loader->load($this);
		if ($this->batches !== null) {
			throw new RelationLoaderException("Supply batches during fetch(), before load() runs for {$this->label()}.");
		}
		$this->store->finish();
	}

	/** Let descendants share this query or join and include their required columns. */
	public function bindSource(QuerySourceInterface $source): void
	{
		$this->getFetchMapping()->bind($this, $source);
	}

	public function hasSource(): bool
	{
		return $this->getFetchMapping()->isMapped($this);
	}

	public function getSource(): QuerySourceInterface
	{
		return $this->getFetchMapping()->source($this);
	}

	public function getQuery(): SelectQuery
	{
		return $this->getSource()->getQuery();
	}

	public function isJoinedAttachment(): bool
	{
		$mapping = $this->getFetchMapping();

		return $this->hasSource() && $mapping->isMapped($this->parent)
			&& $this->getQuery() === $mapping->anchor($this->parent)->getQuery();
	}

	public function returnsMany(): bool
	{
		return $this->selection->getDefinition()->getCardinality()->isMany();
	}
}
