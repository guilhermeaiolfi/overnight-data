<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ArrayObject;
use Closure;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\FixedTargetRelationInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Definition\Relation\RelationSchemaResolverInterface;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Query\Relation\Loader\MatchesByKeyInterface;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RelationLoadKnowledge;
use WeakMap;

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

	public readonly ?self $next;
	public readonly self $first;
	public readonly self $result;
	public readonly ?RelationSchema $link;
	public readonly ?RelationKeyPairing $pairing;
	public readonly string $sourceKey;

	/** @var array<int, array<int, Record>> */
	private array $owners = [];

	/** @var array<int, Record> */
	private array $pending = [];

	/** @var WeakMap<Record, ArrayObject<int, Record>>|null */
	private ?WeakMap $members = null;

	/** @internal Build the resolved links of a single selected path. */
	public function __construct(
		public readonly RelationRef $selection,
		LoadBranch $parent,
		private readonly LoaderInterface $loader,
		private readonly LoadRuntime $runtime,
		private readonly int $step = 0,
	) {
		parent::__construct($parent);
		$this->setFetchMapping($runtime->getFetchMapping());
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


	/** @var array<int, int> Number of parents already matched to each shared target. */
	private array $matchedCounts = [];

	/** @return list<int|string|array<string, scalar>> */
	public function references(): array
	{
		$fields = $this->keys()->getLeftFields();
		$tuples = $this->parent->getDistinctKeyValues($fields);

		return count($fields) === 1 ? array_column($tuples, $fields[0]) : $tuples;
	}

	/** @param array<string, mixed> $fields */
	public function put(array $fields, ?Record $owner = null): Record
	{
		if ($this->link === null && $this->selection->getRelationPath()->destination === null) {
			throw new RelationLoaderException("Use putTarget() with a resolved destination for {$this->label()}.");
		}
		$record = $this->place($fields) ?? throw new RelationLoaderException("Missing identity on {$this->label()}.");
		$key = spl_object_id($record);
		$this->pending[$key] = $record;
		if ($owner !== null) {
			$this->owners[$key][spl_object_id($owner)] = $owner;
		}

		return $record;
	}

	/** Extract declared logical fields. Keep expressions local to the projection. */
	public function extract(array $row): ?array
	{
		return $this->mappedRow($row)[0] ?? null;
	}

	/** Receive one mapped SQL row, including expressions and writable flat keys. */
	public function putRow(array $row, ?Record $owner = null): ?Record
	{
		$mapped = $this->mappedRow($row);
		if ($mapped === null) {
			return null;
		}
		[$fields, $extras] = $mapped;
		$record = $this->put($fields, $owner);
		if ($extras !== []) {
			$this->mergeProjection($record, $extras);
		}
		if ($this->next !== null) {
			$this->captureExpressions($record, $row);
		}
		$this->runtime->ingestFlatKeys($this, $row);

		return $record;
	}

	/** A deferred target has already assembled its own read-only projection. */
	public function putTarget(Record $owner, CollectionInterface $target, array $fields, array $projection): void
	{
		if ($this->selection->getRelationPath()->destination !== null || $this->resolve($owner)?->target !== $target) {
			throw new RelationLoaderException("Invalid destination for {$this->label()}.");
		}
		$record = $this->place($fields, $target, $projection) ?? throw new RelationLoaderException('Missing dynamic destination identity.');
		$this->correlate($record, [$owner]);
	}

	/** @internal Correlate only after all enrichment passes have finished. */
	public function finish(): void
	{
		if ($this->pending === []) {
			return;
		}
		$required = $this->getRequiredFieldNames();
		foreach ($this->pending as $key => $record) {
			foreach ($required as $field) {
				if (! $record->has($field)) {
					throw LoadRuntimeException::missingRecordField($field);
				}
			}
			$this->correlate($record, $this->owners[$key] ?? []);
		}
		$this->pending = $this->owners = [];
	}

	/** @internal */
	public function clearInput(): void
	{
		parent::clearInput();
		$this->pending = $this->owners = [];
	}

	/** @return array{array, array}|null */
	private function mappedRow(array $row): ?array
	{
		[$values, $extras] = $this->getFetchMapping()->columnsFor($this)->extractRequired($row);
		$collection = $this->getCollection();
		if ($collection->hasPrimaryKey()) {
			$nulls = 0;
			$key = $collection->getPrimaryKey();
			foreach ($key as $field) {
				if (! array_key_exists($field, $values)) {
					throw LoadRuntimeException::missingRecordField($field);
				}
				if ($values[$field] === null) {
					++$nulls;
				}
			}
			if ($nulls === count($key) && $this->isJoinedAttachment()) {
				return null;
			}
			if ($nulls > 0) {
				throw new RelationLoaderException("Incomplete identity for {$this->label()}.");
			}
		} elseif ($this->isJoinedAttachment() && array_filter($values, static fn ($value) => $value !== null) === []) {
			return null;
		}

		return [$values, $extras];
	}

	private function captureExpressions(Record $record, array $row): void
	{
		$values = $this->getFetchMapping()->itemExpressions($this->result, $row);
		if ($values !== []) {
			$this->mergeProjection($record, $values, 'expressions');
		}
	}

	/** @internal */
	public function releaseSelections(): void
	{
		$this->members = null;
		parent::releaseSelections();
	}

	/** Fold the ordered links only when the public projection needs them. */
	public function members(Record $owner): Record|array|null
	{
		$items = [];
		if ($this->first->next === null) {
			$items = ($this->first->members[$owner] ?? null)?->getArrayCopy() ?? [];
		} else {
			$this->first->collect($owner, $items);
		}

		return $this->returnsMany() ? array_values($items) : (reset($items) ?: null);
	}

	private function collect(Record $owner, array &$items, array $sources = [], ?string $identity = null, array $expressions = []): void
	{
		foreach ($this->members[$owner] ?? [] as $id => $record) {
			if ($this->next === null) {
				$key = $identity === null ? $id : $identity . '/' . $id;
				$items[$key] = $identity === null ? $record : ['target' => $record, 'identity' => $key, 'sources' => $sources, 'expressions' => $expressions];

				continue;
			}

			if (! $this->getCollection()->hasPrimaryKey()) {
				$this->next->collect($record, $items, $sources, $identity, $expressions);

				continue;
			}
			$this->next->collect(
				$record,
				$items,
				$sources + [$this->sourceKey => $record],
				($identity ?? '') . '/' . $id,
				$expressions + $this->expressionsFor($record),
			);
		}
	}

	/** @var array<string, RelationSchema> */
	private array $resolved = [];

	/** Resolve once per distinct discriminator tuple, retaining canonical PHP types. */
	public function resolve(Record $owner): ?RelationSchema
	{
		if (! $this->parent->contains($owner)) {
			throw new RelationLoaderException("Foreign owner for '{$this->label()}'.");
		}
		$role = $this->getRelation();
		if ($this->link !== null || ! $role instanceof RelationSchemaResolverInterface) {
			return $this->link;
		}
		$fields = $role->getResolverFields();
		$tuple = $this->parent->extractTuple($owner, $fields);
		if ($tuple === null) {
			return null;
		}

		return $this->resolved[serialize($tuple)] ??= $this->selection->getRelationPath()->resolveStep($this->step, array_combine($fields, $tuple));
	}

	/** @internal An indexed lookup proves the pairing. Explicit bindings must prove it separately. */
	public function correlate(Record $target, array $owners): void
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
					$this->assertMatch($pairing, $owner, $target);
				}
				$this->attach($owner, $target);
			}

			return;
		}
		if (! $this->owns($target, $this->getCollection())) {
			throw new RelationLoaderException("Foreign target for '{$this->label()}'.");
		}

		$keys = $this->keys();
		$tuple = $this->extractTuple($target, $keys->getRightFields());
		if ($tuple === null) {
			return;
		}

		// The parent index only appends. A shared target can recur in every SQL chunk.
		$matches = $this->parent->findRecordsByKey($keys->getLeftFields(), $tuple);
		$count = count($matches);
		for ($i = $this->matchedCounts[spl_object_id($target)] ?? 0; $i < $count; ++$i) {
			$this->attach($matches[$i], $target);
		}
		if ($count > 1) {
			$this->matchedCounts[spl_object_id($target)] = $count;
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

	private function attach(Record $owner, Record $target): void
	{
		$id = spl_object_id($target);
		$this->members ??= new WeakMap();
		$members = $this->members[$owner] ??= new ArrayObject();
		if (isset($members[$id])) {
			return;
		}
		$many = $this->getRelation()->getCardinality()->isMany();
		if (! $many && count($members) > 0) {
			throw new RelationLoaderException("Multiple records match singular relation '{$this->label()}'.");
		}
		$members[$id] = $this->register($target);
	}

	private function assertMatch(RelationKeyPairing $keys, Record $owner, Record $target): void
	{
		$a = $this->parent->extractTuple($owner, $keys->getLeftFields());
		$b = $this->extractTuple($target, $keys->getRightFields());
		if ($a === null || $b === null || KeyEncoder::encodeTuple($a) !== KeyEncoder::encodeTuple($b)) {
			throw new RelationLoaderException("Mismatched link for '{$this->selection->getName()}'.");
		}
	}

	/** A loader may report a different result for each owner, including empty lists. */
	public function setCoverage(RelationLoadKnowledge $coverage, ?Record $owner = null): void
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

	public function coverage(Record $owner): RelationLoadKnowledge
	{
		$id = spl_object_id($owner);
		$reported = $this->ownerCoverage[$id] ?? $this->coverage
			?? ($this->loader instanceof MatchesByKeyInterface ? RelationLoadKnowledge::Full : RelationLoadKnowledge::Unknown);
		if ($reported !== RelationLoadKnowledge::Full) {
			return $reported;
		}
		if ($this->next !== null) {
			foreach ($this->members[$owner] ?? [] as $item) {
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
		$this->finish();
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
