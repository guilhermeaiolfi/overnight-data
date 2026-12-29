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
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Query\Relation\Loader\MatchesByKeyInterface;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\SourceMap;
use ON\Data\Record\Record;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\DeferredRelationNode;
use ON\Data\Schema\FieldNode;
use function sprintf;
use WeakMap;

/** @internal Runtime execution node for one resolved relation link. */
final class RelationLoadBranch extends LoadBranch
{
	private ?RelationCoverage $coverage = null;

	/** Coverage of the underlying key slice is independent of public membership. */
	private ?RelationCoverage $sliceCoverage = null;

	private readonly LoadBranch $parentBranch;
	private readonly ?self $next;
	private readonly self $first;
	private readonly self $result;
	private readonly ?RelationSchema $link;
	private readonly ?RelationKeyPairing $pairing;
	private readonly string $sourceKey;
	private ?Load $load = null;

	/** @var array<int, array<int, Record>> */
	private array $owners = [];

	/** @var array<int, Record> */
	private array $pending = [];

	/** @var WeakMap<Record, ArrayObject<int, Record>>|null */
	private ?WeakMap $members = null;

	/** @var array<int, RelationCoverage> */
	private array $ownerCoverage = [];

	/** @var array<int, int> Number of parents already matched to each shared target. */
	private array $matchedCounts = [];

	/** @var array<string, RelationSchema> */
	private array $resolved = [];

	/** Build the resolved links of a single selected path. */
	public function __construct(
		private readonly RelationRef $selection,
		LoadBranch $parent,
		private readonly LoaderInterface $loader,
		private readonly LoadRuntime $runtime,
		private readonly int $step = 0,
	) {
		$this->parentBranch = $parent;
		parent::__construct($parent);
		$this->setFetchMapping($runtime->getFetchMapping());
		$parent->addChild($this);
		$path = $selection->getRelationPath();
		$this->first = $step === 0
			? $this
			: ($parent instanceof self ? $parent->first : throw new LogicException('Nested relation step requires a RelationLoadBranch parent.'));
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

	public function getLoad(): Load
	{
		return $this->load ??= new Load($this);
	}

	public function getParent(): LoadBranch
	{
		return $this->parentBranch;
	}

	public function getSelection(): RelationRef
	{
		return $this->selection;
	}

	public function getLabel(): string
	{
		return $this->selection->getPathKey();
	}

	public function getFirst(): self
	{
		return $this->first;
	}

	public function getNext(): ?self
	{
		return $this->next;
	}

	public function getResult(): self
	{
		return $this->result;
	}

	public function getLink(): ?RelationSchema
	{
		return $this->link;
	}

	public function getPairing(): ?RelationKeyPairing
	{
		return $this->pairing;
	}

	public function getSourceKey(): string
	{
		return $this->sourceKey;
	}

	public function observeSlices(RelationCoverage $coverage): void
	{
		$this->sliceCoverage = $coverage === RelationCoverage::Full ? $this->selection->getCoverage() : $coverage;
	}

	public function getSliceCoverage(): ?RelationCoverage
	{
		return $this->sliceCoverage;
	}

	/** A deferred read or an independent statement must supply its own rows. */
	public function prepare(): ?Closure
	{
		$work = $this->loader->fetch($this->getLoad());
		$this->expectsRows = $work !== null || ($this->hasSource() && ! $this->isJoinedAttachment());

		return $work;
	}

	/** Only the first loader applies the public selection's filters, ordering and strategy. */
	public function getSelectionOptions(): ?RelationRef
	{
		return $this === $this->first ? $this->selection : null;
	}

	public function getKeys(): RelationKeyPairing
	{
		return $this->pairing ?? throw new RelationLoaderException("Supply an explicit owner for {$this->getLabel()} without a key pairing.");
	}

	/** @return list<int|string|array<string, scalar>> */
	public function getReferences(): array
	{
		$fields = $this->getKeys()->getLeftFields();
		$tuples = $this->parentBranch->getDistinctKeyValues($fields);

		return count($fields) === 1 ? array_column($tuples, $fields[0]) : $tuples;
	}

	/** @return list<string> */
	public function getDeferredPaths(): array
	{
		$node = $this->parentBranch->getRepresentationSchema()->get($this->selection->getName());
		if (! $node instanceof DeferredRelationNode) {
			throw new RelationLoaderException(sprintf("Expected deferred relation '%s'.", $this->selection->getName()));
		}

		return $node->getDeferredPaths();
	}

	public function getQueryRelation(): RelationRef
	{
		if (! $this->getFetchMapping()->isMapped($this->parentBranch)) {
			throw RelationLoaderException::joinedLoadRequiresParentQuery($this->selection);
		}

		$anchor = $this->getFetchMapping()->getAnchor($this->parentBranch);
		if ($this !== $this->first) {
			return new RelationRef($anchor->getQuery(), $this->getRelation(), $anchor instanceof RelationRef ? $anchor : null);
		}

		return $anchor->relation($this->getRelation()->getName(), $this->selection->getAlias());
	}

	public function getSourceMap(): SourceMap
	{
		return $this->getFetchMapping()->getSourceMap($this);
	}

	public function allocateColumn(SelectQuery $query, ValueExpressionInterface $expression): string
	{
		return $this->getFetchMapping()->allocateColumn($query, $expression);
	}

	/** @param array<string, mixed> $fields */
	public function put(array $fields, ?Record $owner = null): Record
	{
		if ($this->link === null && $this->selection->getRelationPath()->destination === null) {
			throw new RelationLoaderException("Use putTarget() with a resolved destination for {$this->getLabel()}.");
		}
		$record = $this->place($fields) ?? throw new RelationLoaderException("Missing identity on {$this->getLabel()}.");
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
			throw new RelationLoaderException("Invalid destination for {$this->getLabel()}.");
		}
		$record = $this->place($fields, $target, $projection) ?? throw new RelationLoaderException('Missing dynamic destination identity.');
		$this->correlate($record, [$owner]);
	}

	/** Correlate only after all enrichment passes have finished. */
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

	public function clearInput(): void
	{
		parent::clearInput();
		$this->pending = $this->owners = [];
	}

	/** @return array{array, array}|null */
	private function mappedRow(array $row): ?array
	{
		[$values, $extras] = $this->getFetchMapping()->getColumns($this)->extractRequired($row);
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
				throw new RelationLoaderException("Incomplete identity for {$this->getLabel()}.");
			}
		} elseif ($this->isJoinedAttachment() && array_filter($values, static fn ($value) => $value !== null) === []) {
			return null;
		}

		return [$values, $extras];
	}

	private function captureExpressions(Record $record, array $row): void
	{
		$values = $this->getFetchMapping()->getItemExpressions($this->result, $row);
		if ($values !== []) {
			$this->mergeProjection($record, $values, 'expressions');
		}
	}

	public function releaseSelections(): void
	{
		$this->members = null;
		$this->load = null;
		parent::releaseSelections();
	}

	/** Fold the ordered links only when the public projection needs them. */
	public function getMembers(Record $owner): Record|array|null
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
				$expressions + $this->getExpressions($record),
			);
		}
	}

	/** Resolve once per distinct discriminator tuple, retaining canonical PHP types. */
	public function resolve(Record $owner): ?RelationSchema
	{
		if (! $this->parentBranch->contains($owner)) {
			throw new RelationLoaderException("Foreign owner for '{$this->getLabel()}'.");
		}
		$role = $this->getRelation();
		if ($this->link !== null || ! $role instanceof RelationSchemaResolverInterface) {
			return $this->link;
		}
		$fields = $role->getResolverFields();
		$tuple = $this->parentBranch->extractTuple($owner, $fields);
		if ($tuple === null) {
			return null;
		}

		return $this->resolved[serialize($tuple)] ??= $this->selection->getRelationPath()->resolveStep($this->step, array_combine($fields, $tuple));
	}

	/** An indexed lookup proves the pairing. Explicit bindings must prove it separately. */
	public function correlate(Record $target, array $owners): void
	{
		if ($owners !== []) {
			foreach ($owners as $owner) {
				$link = $this->resolve($owner);
				if ($link === null && $this->getRelation() instanceof RelationSchemaResolverInterface) {
					throw new RelationLoaderException("Unresolved destination for '{$this->getLabel()}'.");
				}
				if (! $this->owns($target, $link?->target ?? $this->getCollection())) {
					throw new RelationLoaderException("Foreign target for '{$this->getLabel()}'.");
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
			throw new RelationLoaderException("Foreign target for '{$this->getLabel()}'.");
		}

		$keys = $this->getKeys();
		$tuple = $this->extractTuple($target, $keys->getRightFields());
		if ($tuple === null) {
			return;
		}

		// The parent index only appends. A shared target can recur in every SQL chunk.
		$matches = $this->parentBranch->findRecordsByKey($keys->getLeftFields(), $tuple);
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
			throw new RelationLoaderException("Multiple records match singular relation '{$this->getLabel()}'.");
		}
		$members[$id] = $this->register($target);
	}

	private function assertMatch(RelationKeyPairing $keys, Record $owner, Record $target): void
	{
		$a = $this->parentBranch->extractTuple($owner, $keys->getLeftFields());
		$b = $this->extractTuple($target, $keys->getRightFields());
		if ($a === null || $b === null || KeyEncoder::encodeTuple($a) !== KeyEncoder::encodeTuple($b)) {
			throw new RelationLoaderException("Mismatched link for '{$this->selection->getName()}'.");
		}
	}

	/** A loader may report a different result for each owner, including empty lists. */
	public function setCoverage(RelationCoverage $coverage, ?Record $owner = null): void
	{
		if ($owner === null) {
			$this->coverage = $coverage;
		} else {
			if (! $this->parentBranch->contains($owner)) {
				throw new RelationLoaderException("Foreign owner for '{$this->getLabel()}'.");
			}
			$this->ownerCoverage[spl_object_id($owner)] = $coverage;
		}
	}

	public function getCoverage(Record $owner): RelationCoverage
	{
		$id = spl_object_id($owner);
		$reported = $this->ownerCoverage[$id] ?? $this->coverage
			?? ($this->loader instanceof MatchesByKeyInterface ? RelationCoverage::Full : RelationCoverage::Unknown);
		if ($reported !== RelationCoverage::Full) {
			return $reported;
		}
		if ($this->next !== null) {
			foreach ($this->members[$owner] ?? [] as $item) {
				$next = $this->next->getCoverage($item);
				if ($next !== RelationCoverage::Full) {
					return $next;
				}
			}
		}

		return $this->selection->getCoverage();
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

	public function consumeRows(): void
	{
		$this->loader->load($this->getLoad());
		if ($this->batches !== null) {
			throw new RelationLoaderException("Supply batches during fetch(), before load() runs for {$this->getLabel()}.");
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
		return $this->getFetchMapping()->getSource($this);
	}

	public function getQuery(): SelectQuery
	{
		return $this->getSource()->getQuery();
	}

	public function isJoinedAttachment(): bool
	{
		$mapping = $this->getFetchMapping();

		return $this->hasSource() && $mapping->isMapped($this->parentBranch)
			&& $this->getQuery() === $mapping->getAnchor($this->parentBranch)->getQuery();
	}

	public function returnsMany(): bool
	{
		return $this->selection->getDefinition()->getCardinality()->isMany();
	}
}
