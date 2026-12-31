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
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Query\Relation\Loader\MatchesByKeyInterface;
use ON\Data\Record\KeyTuple;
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

	private ?self $next;
	private readonly ?RelationSchema $link;
	private readonly ?RelationKeyPairing $pairing;
	private readonly string $sourceKey;
	private bool $expectsRows = false;
	private ?iterable $batches = null;
	private ?Load $load = null;
	private ?Closure $closeLoad = null;

	/** @var array<array-key, true> Records ingested by this branch. */
	private array $placements = [];

	/** @var array<array-key, array<array-key, Record>> */
	private array $owners = [];

	/** @var array<array-key, Record> */
	private array $pending = [];

	/** @var WeakMap<object, ArrayObject<array-key, Record>>|null */
	private ?WeakMap $members = null;

	/** @var WeakMap<object, array<string, mixed>>|null */
	private ?WeakMap $expressions = null;

	/** @var WeakMap<object, Closure(): array<string, mixed>>|null */
	private ?WeakMap $projections = null;

	/** @var array<array-key, RelationCoverage> */
	private array $ownerCoverage = [];

	/** @var array<array-key, int> Number of parents already matched to each shared target. */
	private array $matchedCounts = [];

	/** @var array<string, RelationSchema> */
	private array $resolved = [];

	/** Build the resolved links of a single selected path. */
	public function __construct(
		private readonly RelationRef $selection,
		LoadBranch $parent,
		private readonly LoaderInterface $loader,
		FetchMapping $mapping,
		private readonly int $step = 0,
	) {
		parent::__construct($parent);
		$this->setFetchMapping($mapping);
		$parent->addChild($this);
		if ($step > 0 && ! $parent instanceof self) {
			throw new LogicException('Nested relation step requires a RelationLoadBranch parent.');
		}
		$path = $selection->getRelationPath();
		$this->link = $path->fixedStep($step);
		$this->pairing = $this->link?->keys ?? $this->customPairing();
		$this->sourceKey = FieldNode::sourcePathKey($path->sourcePath($this->getRelation()));
		$next = $path->steps[$step + 1] ?? null;
		$this->next = $next === null ? null : new self(
			$selection,
			$this,
			$selection->getQuery()->resolveLoader($selection, $next),
			$mapping,
			$step + 1,
		);
	}

	public function getLoad(): Load
	{
		return $this->load ??= new Load($this, $this->closeLoad);
	}

	public function closeLoad(): void
	{
		$close = $this->closeLoad;
		$this->closeLoad = null;
		$this->load = null;
		if ($close !== null) {
			$close();
		}
	}

	public function getParent(): LoadBranch
	{
		$parent = parent::getParent();
		assert($parent !== null);

		return $parent;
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
		$level = $this;
		while ($level->step > 0) {
			$parent = $level->getParent();
			assert($parent instanceof self);
			$level = $parent;
		}

		return $level;
	}

	public function getNext(): ?self
	{
		return $this->next;
	}

	public function getResult(): self
	{
		$level = $this;
		while ($level->next !== null) {
			$level = $level->next;
		}

		return $level;
	}

	public function getPairing(): ?RelationKeyPairing
	{
		return $this->pairing;
	}

	public function getSourceKey(): string
	{
		return $this->sourceKey;
	}

	/**
	 * Collect confirmed per-step structural membership for $owner along this relation chain,
	 * including intermediate links whose later step yields no visible destination.
	 *
	 * @return list<array{step: int, owner: Record, members: list<Record>, coverage: RelationCoverage}>
	 */
	public function getStepObservations(Record $owner): array
	{
		$observations = [];
		$this->getFirst()->collectStepObservations($owner, $observations);

		return $observations;
	}

	/**
	 * @param list<array{step: int, owner: Record, members: list<Record>, coverage: RelationCoverage}> $observations
	 */
	private function collectStepObservations(Record $owner, array &$observations): void
	{
		$members = $this->getLinkedRecords($owner);
		$observations[] = [
			'step' => $this->step,
			'owner' => $owner,
			'members' => $members,
			'coverage' => $this->resolveOwnCoverage($owner),
		];
		if ($this->next === null) {
			return;
		}
		foreach ($members as $member) {
			$this->next->collectStepObservations($member, $observations);
		}
	}

	private function resolveOwnCoverage(Record $owner): RelationCoverage
	{
		$reported = $this->ownerCoverage[$owner->getIdentity()] ?? $this->coverage
			?? ($this->loader instanceof MatchesByKeyInterface ? RelationCoverage::Full : RelationCoverage::Unknown);

		return $reported === RelationCoverage::Full ? $this->selection->getCoverage() : $reported;
	}

	/** @return list<Record> */
	private function getLinkedRecords(Record $owner): array
	{
		$records = ($this->members[$owner->getKey() ?? $owner] ?? null)?->getArrayCopy() ?? [];

		return array_map($this->getCurrent(...), array_values($records));
	}

	/** A deferred read or an independent statement must supply its own rows. */
	public function prepare(): ?Closure
	{
		$work = $this->loader->fetch($this->getLoad());
		$mapping = $this->getFetchMapping();
		$this->expectsRows = $work !== null || ($mapping->isMapped($this) && ! $mapping->isJoinedAttachment($this));

		return $work;
	}

	/** Only the first loader applies the public selection's filters, ordering and strategy. */
	public function getSelectionOptions(): ?RelationRef
	{
		return $this->step === 0 ? $this->selection : null;
	}

	public function getKeys(): RelationKeyPairing
	{
		return $this->pairing ?? throw new RelationLoaderException("Supply an explicit owner for {$this->getLabel()} without a key pairing.");
	}

	/**
	 * @param list<string>|null $fields
	 * @return list<scalar|array<string, scalar>>
	 */
	public function getReferences(?array $fields = null): array
	{
		$fields ??= $this->getKeys()->getLeftFields();
		if ($fields === []) {
			return [];
		}
		$tuples = $this->getParent()->getDistinctKeyValues($fields);

		return count($fields) === 1 ? array_column($tuples, $fields[0]) : $tuples;
	}

	/** @return list<string> */
	public function getDeferredPaths(): array
	{
		$node = $this->getParent()->getRepresentationSchema()->get($this->selection->getName());
		if (! $node instanceof DeferredRelationNode) {
			throw new RelationLoaderException(sprintf("Expected deferred relation '%s'.", $this->selection->getName()));
		}

		return $node->getDeferredPaths();
	}

	public function setRows(iterable $rows): void
	{
		parent::setRows($rows);
		$this->batches = null;
	}

	/** @param iterable<iterable> $batches */
	public function setBatches(iterable $batches): void
	{
		$this->clearRows();
		$this->batches = $batches;
	}

	public function takeBatches(): ?iterable
	{
		$batches = $this->batches;
		$this->batches = null;

		return $batches;
	}

	public function hasSuppliedRows(): bool
	{
		return $this->rows !== null || $this->batches !== null;
	}

	public function hasOwnInput(): bool
	{
		return $this->expectsRows || $this->hasSuppliedRows();
	}

	public function isAwaitingRows(): bool
	{
		return $this->expectsRows && $this->rows === null && $this->batches === null;
	}

	public function releaseRows(): void
	{
		parent::releaseRows();
		$this->batches = null;
		$this->expectsRows = false;
	}

	/** @param array<string, mixed> $fields */
	public function put(array $fields, ?Record $owner = null): Record
	{
		if ($this->link === null && $this->selection->getRelationPath()->destination === null) {
			throw new RelationLoaderException("Use putTarget() with a resolved destination for {$this->getLabel()}.");
		}
		if ($owner !== null) {
			$this->assertOwner($owner);
		}
		$record = $this->placeRecord($this->getCollection(), $fields) ?? throw new RelationLoaderException("Missing identity on {$this->getLabel()}.");
		$key = $record->getIdentity();
		$this->pending[$key] = $record;
		if ($owner !== null) {
			$this->owners[$key][$owner->getIdentity()] = $owner;
		}

		return $record;
	}

	/** Receive one mapped SQL row, including expressions and requested source fields. */
	public function putRow(array $row, ?Record $owner = null): ?Record
	{
		if ($owner !== null) {
			$this->assertOwner($owner);
		}
		$mapping = $this->getFetchMapping();
		$mapped = $mapping->extractRow($this, $row);
		if ($mapped === null) {
			return null;
		}
		[$fields, $extras] = $mapped;
		$record = $this->put($fields, $owner);
		if ($extras !== []) {
			$this->mergeExtras($record, $extras);
		}
		if ($this->next !== null) {
			$expressions = $mapping->getItemExpressions($this->getResult(), $row);
			if ($expressions !== []) {
				self::mergeMap($this->expressions, $record, $expressions);
			}
		}

		return $record;
	}

	/** Supply a projection factory for fresh PHP values at each placement. */
	public function putTarget(Record $owner, CollectionInterface $target, array $fields, Closure $projection): void
	{
		if ($this->selection->getRelationPath()->destination !== null || $this->resolve($owner)?->target !== $target) {
			throw new RelationLoaderException("Invalid destination for {$this->getLabel()}.");
		}
		$record = $this->placeRecord($target, $fields, $projection) ?? throw new RelationLoaderException('Missing dynamic destination identity.');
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
			$record = $this->getCurrent($record);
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
		$this->closeLoad();
		$this->pending = $this->owners = [];
		parent::clearInput();
	}

	public function releaseSelections(): void
	{
		$this->closeLoad();
		$this->pending = $this->owners = [];
		$this->expressions = $this->projections = $this->members = null;
		$next = $this->next;
		parent::releaseSelections();
		if ($next !== null) {
			$next->releaseSelections();
			$this->next = null;
		}
	}

	/** @return array<string, mixed>|null */
	public function getDeferredProjection(Record $record): ?array
	{
		return isset($this->projections[$record->getKey() ?? $record]) ? ($this->projections[$record->getKey() ?? $record])() : null;
	}

	/**
	 * Fold the ordered links only when the public projection needs them.
	 *
	 * @return list<Record|array{target: Record, identity: string, sources: array<string, Record>, expressions: array}>
	 */
	public function getMembers(Record $owner): array
	{
		$first = $this->getFirst();
		$items = [];
		if ($first->next === null) {
			$items = $first->getLinkedRecords($owner);
		} else {
			$first->collect($owner, $items);
			$items = array_values($items);
		}

		return $this->returnsMany() ? $items : ($items === [] ? [] : [$items[0]]);
	}

	private function collect(Record $owner, array &$items, array $sources = [], ?string $identity = null, array $expressions = []): void
	{
		foreach ($this->members[$owner->getKey() ?? $owner] ?? [] as $id => $record) {
			$record = $this->getCurrent($record);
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
				$expressions + ($this->expressions[$record->getKey() ?? $record] ?? []),
			);
		}
	}

	/** Resolve once per distinct discriminator tuple, retaining canonical database types. */
	public function resolve(Record $owner): ?RelationSchema
	{
		if (! $this->getParent()->contains($owner)) {
			throw new RelationLoaderException("Foreign owner for '{$this->getLabel()}'.");
		}
		$role = $this->getRelation();
		if ($this->link !== null || ! $role instanceof RelationSchemaResolverInterface) {
			return $this->link;
		}
		$fields = $role->getResolverFields();
		$tuple = self::extractKeyTuple($fields, $owner);
		if ($tuple === null) {
			return null;
		}

		return $this->resolved[KeyTuple::encode($tuple)] ??= $this->selection->getRelationPath()->resolveStep($this->step, array_combine($fields, $tuple));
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
		$tuple = self::extractKeyTuple($keys->getRightFields(), $target);
		if ($tuple === null) {
			return;
		}

		// The parent index only appends. A shared target can recur in every SQL chunk.
		$matches = $this->getParent()->findRecordsByKey($keys->getLeftFields(), $tuple);
		$count = count($matches);
		for ($i = $this->matchedCounts[$target->getIdentity()] ?? 0; $i < $count; ++$i) {
			$this->attach($matches[$i], $target);
		}
		if ($count > 1) {
			$this->matchedCounts[$target->getIdentity()] = $count;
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

	private function placeRecord(CollectionInterface $collection, array $fields, ?Closure $projection = null): ?Record
	{
		$record = $this->ingest($collection, $fields);
		if ($collection->hasPrimaryKey() && self::extractKeyTuple($collection->getPrimaryKey(), $record) === null) {
			return null;
		}
		$this->placements[spl_object_id($record->getKey() ?? $record)] = true;
		if ($projection !== null) {
			$this->projections ??= new WeakMap();
			$this->projections[$record->getKey() ?? $record] = $projection;
		}

		return $record;
	}

	private function owns(Record $record, CollectionInterface $collection): bool
	{
		return isset($this->placements[spl_object_id($record->getKey() ?? $record)]) && $record->collection === $collection;
	}

	private function isPending(Record $record): bool
	{
		return $this->owns($record, $record->collection) && isset($this->pending[$record->getIdentity()]);
	}

	private function assertOwner(Record $owner): void
	{
		$parent = $this->getParent();
		if (! $parent->contains($owner) && ! ($parent instanceof self && $parent->isPending($owner))) {
			throw new RelationLoaderException("Foreign owner for '{$this->getLabel()}'.");
		}
	}

	private function attach(Record $owner, Record $target): void
	{
		$id = $target->getIdentity();
		$this->members ??= new WeakMap();
		$members = $this->members[$owner->getKey() ?? $owner] ??= new ArrayObject();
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
		$a = self::extractKeyTuple($keys->getLeftFields(), $owner);
		$b = self::extractKeyTuple($keys->getRightFields(), $target);
		if ($a === null || $b === null || KeyTuple::encode($a) !== KeyTuple::encode($b)) {
			throw new RelationLoaderException("Mismatched link for '{$this->selection->getName()}'.");
		}
	}

	/** A loader may report a different result for each owner, including empty lists. */
	public function setCoverage(RelationCoverage $coverage, ?Record $owner = null): void
	{
		if ($owner === null) {
			$this->coverage = $coverage;
		} else {
			if (! $this->getParent()->contains($owner)) {
				throw new RelationLoaderException("Foreign owner for '{$this->getLabel()}'.");
			}
			$this->ownerCoverage[$owner->getIdentity()] = $coverage;
		}
	}

	public function getCoverage(Record $owner): RelationCoverage
	{
		return $this->getFirst()->resolveLinkCoverage($owner);
	}

	private function resolveLinkCoverage(Record $owner): RelationCoverage
	{
		$id = $owner->getIdentity();
		$reported = $this->ownerCoverage[$id] ?? $this->coverage
			?? ($this->loader instanceof MatchesByKeyInterface ? RelationCoverage::Full : RelationCoverage::Unknown);
		if ($reported !== RelationCoverage::Full) {
			return $reported;
		}
		if ($this->next !== null) {
			foreach ($this->members[$owner->getKey() ?? $owner] ?? [] as $item) {
				$next = $this->next->resolveLinkCoverage($item);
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

	public function returnsMany(): bool
	{
		return $this->selection->getDefinition()->getCardinality()->isMany();
	}
}
