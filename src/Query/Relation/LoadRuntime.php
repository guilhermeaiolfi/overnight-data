<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use Closure;
use InvalidArgumentException;
use ON\Data\Database\Exception\QueryExecutionException;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Mapper\Exception\ConversionException;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\Mapper\Support\ArrayPathExpander;
use ON\Data\Query\DerivedOutputColumns;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\RecordLiteral;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\ProjectionMode;
use ON\Data\Query\Result\RecordRepresentation;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\SourceMap;
use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\AbstractRelationNode;
use ON\Data\Schema\RelationNode;
use ON\Data\Schema\RepresentationSchema;
use Throwable;

final class LoadRuntime
{
	/**
	 * @var array<string, RelationLoadBranch>
	 */
	private array $branches = [];

	/** @var array<int, Closure> */
	private array $continuations = [];

	private bool $prepared = false;

	private RootLoadBranch $rootBranch;

	private FetchMapping $mapping;

	private readonly SelectQuery $rootQuery;
	private readonly ProjectionMode $mode;

	public function __construct(
		SelectQuery $rootQuery,
		private readonly QueryExecutorInterface $executor,
		private readonly ?RepresentationSchema $schema = null,
		?RecordStore $store = null,
	) {
		$this->rootQuery = $rootQuery->forExecution($executor);
		$this->rootBranch = new RootLoadBranch($this->rootQuery, $store);
		$this->mapping = new FetchMapping();
		$this->rootBranch->setFetchMapping($this->mapping);
		$this->mode = ProjectionMode::forQuery($this->rootQuery, $store);
	}

	/**
	 * Run the separate branch from the known left tuple. The owner here is
	 * only a correlation source, never a confirmed row.
	 * @param list<scalar> $values
	 * @return array{members: list<Record>, coverage: RelationCoverage}
	 */
	public static function loadByKey(
		RelationRef $ref,
		array $values,
		QueryExecutorInterface $executor,
		RecordStore $store = new RecordStore(),
	): array {
		$fields = $ref->getRelationPath()->ownerKeyPairing()->getLeftFields();
		if ($fields === [] || count($fields) !== count($values) || ! array_is_list($values)) {
			throw new InvalidArgumentException('Expected the complete, ordered relation key.');
		}
		foreach ($values as $value) {
			if (! is_scalar($value)) {
				throw new InvalidArgumentException('Expected scalar relation key components.');
			}
		}
		$query = $ref->getQuery();

		$load = static function () use ($ref, $values, $fields, $query, $executor, $store): array {
			$runtime = new self($query, $executor, $query->getRepresentationSchema(), $store);
			if ($query !== $runtime->rootQuery) {
				$ref = SourceMap::of($query, $runtime->rootQuery)->remap($ref);
				assert($ref instanceof RelationRef);
			}
			$branch = new RelationLoadBranch($ref, $runtime->rootBranch, $ref->getLoader(), $runtime->mapping);

			try {
				$runtime->prepare($branch);
				if ($runtime->mapping->isJoinedAttachment($branch)) {
					throw UnsupportedQueryException::forReason('A known owner key requires a separate relation load.');
				}
				$owner = $runtime->rootBranch->seed(array_combine($fields, $values));
				$runtime->run($runtime->rootBranch);
				$runtime->reconcileCoverage();

				return [
					'members' => $branch->getResult()->getRecords(),
					'coverage' => $branch->getCoverage($owner),
				];
			} finally {
				$runtime->clearInputs();
				$runtime->rootBranch->releaseSelections();
			}
		};

		return $store->inAtomic() ? $load() : $store->atomic($load);
	}

	public function fetchAll(): array
	{
		$rows = $this->fetchRows(false);

		return is_array($rows) ? $rows : iterator_to_array($rows, false);
	}

	public function fetchOne(): ?array
	{
		foreach ($this->fetchRows(true) as $row) {
			return $row;
		}

		return null;
	}

	/** @internal Release temporary execution contexts after attachment completes. */
	public function releaseSelections(): void
	{
		$this->clearInputs();
		$this->rootBranch->releaseSelections();
	}

	/**
	 * @param list<RecordRepresentation>|null $roots
	 * @return iterable<int, array<string, mixed>>
	 */
	public function fetchRows(bool $single, ?array &$roots = null): iterable
	{
		try {
			return $this->read($single, $roots);
		} catch (Throwable $failure) {
			$this->clearInputs();
			$this->rootBranch->releaseSelections();

			throw $failure;
		} finally {
			$this->clearInputs();
		}
	}

	/**
	 * @param list<RecordRepresentation>|null $roots
	 * @return iterable<int, array<string, mixed>>
	 */
	private function read(bool $single, ?array &$roots): iterable
	{
		$projector = $this->prepareRowProjection();
		$assemble = $this->mode === ProjectionMode::Records;
		if ($assemble) {
			$this->prepare();
		}

		if ($single) {
			$row = $this->executor->fetchOne($this->rootQuery);
			$rows = $row === null ? [] : ($assemble ? $this->rowsForFirstRoot($row) : [$row]);
		} else {
			$rows = $this->executor->fetchAll($this->rootQuery);
		}

		if ($projector !== null) {
			return $projector->project($this->materialize($rows));
		}
		if (! $assemble) {
			if ($roots !== null) {
				$schema = $this->schema ?? throw LoadRuntimeException::schemaMissing();

				return (new RelationOutputProcessor($this->rootQuery->getGateway()))->bindFlat($this->rootBranch, $schema, $rows, $roots);
			}

			return ArrayPathExpander::expandRows($this->materialize($rows));
		}

		if ($this->rootBranch->getChildren() !== []) {
			$this->rootBranch->setRows($rows);
			unset($rows, $row);
			$this->loadChildren();

			return (new RelationOutputProcessor($this->rootQuery->getGateway()))->processRoot($this->rootBranch, null, $roots);
		}

		if ($this->mapping->hasFlatKeys($this->rootBranch)) {
			foreach ($rows as $row) {
				$this->mapping->ingestFlatKeys($this->rootBranch, $row);
			}
		}

		return (new RelationOutputProcessor($this->rootQuery->getGateway()))->processRoot($this->rootBranch, $rows, $roots);
	}

	private function loadChildren(): void
	{
		$columns = $this->mapping->getColumns($this->rootBranch);
		foreach ($this->rootBranch->getRows() as $row) {
			[$fields, $extras] = $columns->extractRequired($row);
			$this->rootBranch->placeRoot($fields, $extras);
			$this->mapping->ingestFlatKeys($this->rootBranch, $row);
		}
		unset($row);
		$this->run($this->rootBranch);
		$this->reconcileCoverage();
	}

	/**
	 * A single SQL row does not contain the whole root when a joined branch is to-many.
	 * Select the root using the original pagination, then fetch its complete joined rows.
	 *
	 * @param array<string, mixed> $firstRow
	 * @return list<array<string, mixed>>
	 */
	private function rowsForFirstRoot(array $firstRow): array
	{
		foreach ($this->branches as $branch) {
			if (! $this->mapping->isJoinedAttachment($branch) || ! $branch->returnsMany() || $this->mapping->getQuery($branch) !== $this->rootQuery) {
				continue;
			}

			$query = $this->rootQuery->copy()->limit(null)->offset(null);
			$columns = $this->mapping->getColumns($this->rootBranch)->getFields();
			foreach ($this->rootBranch->getCollection()->getPrimaryKey() as $fieldName) {
				$query->where($query->field($fieldName)->eq(new RecordLiteral($firstRow[$columns[$fieldName]])));
			}

			return $this->executor->fetchAll($query);
		}

		return [$firstRow];
	}

	private function reconcileSlices(RelationLoadBranch $branch, RelationCoverage $coverage): void
	{
		$pair = $branch->getKeys();
		$references = $branch->getParent()->getDistinctKeyValues($pair->getLeftFields());
		if ($references === []) {
			return;
		}
		$slices = [];
		foreach ($references as $reference) {
			$slices[] = [
				'slice' => new RecordSlice($branch->getCollection(), $pair->getRightFields(), array_values($reference)),
				'coverage' => $coverage,
			];
		}
		$branch->getStore()->reconcileRead($branch->getCollection(), $branch->getRecords(), $slices);
	}

	public function getFetchMapping(): FetchMapping
	{
		return $this->mapping;
	}

	/**
	 * @return iterable<array<string, mixed>>
	 */
	public function iterate(): iterable
	{
		if ($this->mode === ProjectionMode::Records) {
			throw RelationSelectionException::iterateNotSupported();
		}

		$projector = $this->prepareRowProjection();
		$rows = $this->materialize($this->executor->iterate($this->rootQuery));

		return $projector?->project($rows) ?? ArrayPathExpander::expandRows($rows);
	}

	/**
	 * @param iterable<int, array<string, mixed>> $rows
	 * @return iterable<int, array<string, mixed>>
	 */
	private function materialize(iterable $rows): iterable
	{
		$gateway = $this->rootQuery->getGateway();
		$fields = $this->rootQuery->getOutputFields();
		foreach ($rows as $row) {
			foreach ($fields as $alias => $field) {
				if (isset($row[$alias])) {
					try {
						$row[$alias] = $gateway->to(StorageRepresentation::class, $row[$alias], PhpRepresentation::class, LeafNodeResolution::fromField($field));
					} catch (ConversionException $error) {
						throw QueryExecutionException::forQuery($this->rootQuery, $error);
					}
				}
			}

			yield $row;
		}
	}

	private function prepareRowProjection(): ?RowProjection
	{
		if ($this->mode !== ProjectionMode::Row) {
			return null;
		}

		$schema = $this->schema ?? throw LoadRuntimeException::schemaMissing();
		$this->assertUniqueRootSelectionNames();
		$this->mapping->planBranch($this->rootBranch, $schema);
		$this->mapping->applyToQueries();

		return new RowProjection($schema, $this->mapping->getColumns($this->rootBranch));
	}

	/**
	 * @internal Correlate using the destination record, even when the reference uses
	 * a hidden alternate key or the entire public selection is nested.
	 * @param list<string> $fields
	 * @return iterable<array{array<string, mixed>, Closure(): array<string, mixed>}>
	 */
	public function targetRows(array $fields): iterable
	{
		$this->rootBranch->requireFields($fields);

		try {
			$this->prepare();
			$this->rootBranch->setRows($this->executor->fetchAll($this->rootQuery));
			$this->loadChildren();
			$rows = new DeferredRows($this->rootBranch, new RelationOutputProcessor($this->rootQuery->getGateway()));
		} catch (Throwable $failure) {
			$this->clearInputs();
			$this->rootBranch->releaseSelections();

			throw $failure;
		} finally {
			$this->clearInputs();
		}

		foreach ($this->rootBranch->getRecords() as $record) {
			yield [$record->getFields(), $rows->projection($record)];
		}
	}

	private function prepare(?RelationLoadBranch $knownBranch = null): void
	{
		if ($this->prepared) {
			return;
		}

		$schema = $this->schema ?? throw LoadRuntimeException::schemaMissing();

		$this->assertUniqueRootSelectionNames();
		if ($this->rootBranch->getCollection()->hasPrimaryKey()) {
			$this->rootBranch->requirePrimaryKey();
		}
		if ($knownBranch !== null) {
			$this->branches[$knownBranch->getSelection()->getPathKey()] = $knownBranch;
		} else {
			$this->createBranches();
		}
		$branches = $this->relationBranchesByDepth();
		$bound = $this->bindBranches($schema, $branches);
		$this->configureBranches($branches);
		$this->planColumns($schema, $bound);
		if ($this->rootBranch->isManaged()) {
			foreach ([$this->rootBranch, ...$bound] as $branch) {
				$this->mapping->planFlatKeys($branch);
			}
		}
		$this->mapping->applyToQueries();
		$this->prepared = true;
	}

	private function createBranches(): void
	{
		foreach ($this->rootQuery->getSelectedRelations() as $relation) {
			$key = $relation->getPathKey();
			$parentRef = $relation->getParentRelation();
			$parent = $parentRef === null
				? $this->rootBranch
				: ($this->branches[$parentRef->getPathKey()] ?? throw LoadRuntimeException::parentBranchMissing($relation))->getResult();

			$this->branches[$key] = new RelationLoadBranch($relation, $parent, $relation->getLoader(), $this->mapping);
		}
	}

	/**
	 * @param list<RelationLoadBranch> $branches
	 * @return list<RelationLoadBranch> Branches with a projection ready to plan.
	 */
	private function bindBranches(RepresentationSchema $schema, array $branches): array
	{
		$bound = [];
		$this->rootBranch->setRepresentationSchema($schema);
		foreach ($branches as $branch) {
			$parent = $branch->getParent();
			$ref = $branch->getSelection();
			$parentSchema = $parent->getRepresentationSchema();
			$node = $parentSchema->getNodes()[$ref->getName()] ?? null;
			if (! $node instanceof AbstractRelationNode) {
				throw LoadRuntimeException::schemaNodeMissing($ref->getPath());
			}
			if (! $node instanceof RelationNode) {
				$parent->requireFields($node->getRelationPath()->inputFields());

				continue;
			}

			for ($level = $branch; $level !== null; $level = $level->getNext()) {
				$level->setRepresentationSchema($node->getRelatedSchema());
				if ($level->getCollection()->hasPrimaryKey()) {
					$level->requirePrimaryKey();
				}
				if (($pair = $level->getPairing()) !== null) {
					$level->getParent()->requireFields($pair->getLeftFields());
					$level->requireFields($pair->getRightFields());
				}
			}
			$bound[] = $branch->getResult();
		}

		return $bound;
	}

	/** @param list<RelationLoadBranch> $branches */
	private function configureBranches(array $branches): void
	{
		foreach ($branches as $first) {
			for ($branch = $first; $branch !== null; $branch = $branch->getNext()) {
				$work = $branch->prepare();
				if ($work !== null) {
					$this->continuations[spl_object_id($branch)] = $work;
				}
				if ($branch === $first && $branch->getSelection()->getStrategy() === LoadStrategy::JOIN && ! $this->mapping->isJoinedAttachment($branch)) {
					throw RelationLoaderException::joinedLoadingNotImplemented($branch->getSelection());
				}
			}
		}
	}

	/** @param list<RelationLoadBranch> $relationBranches */
	private function planColumns(RepresentationSchema $rootSchema, array $relationBranches): void
	{
		$this->mapping->planBranch($this->rootBranch, $rootSchema);

		foreach ($relationBranches as $branch) {
			$this->mapping->planBranch($branch, $branch->getRepresentationSchema());
		}

		$this->mapping->planRequiredFields($this->rootBranch);

		foreach ($relationBranches as $branch) {
			for ($level = $branch->getFirst(); $level !== null; $level = $level->getNext()) {
				if ($this->mapping->isMapped($level)) {
					$this->mapping->planRequiredFields($level);
				}
			}
		}
	}

	/**
	 * @return list<RelationLoadBranch>
	 */
	private function relationBranchesByDepth(): array
	{
		$branches = array_values($this->branches);
		usort(
			$branches,
			static fn (RelationLoadBranch $left, RelationLoadBranch $right): int => count($left->getSelection()->getPath()) <=> count($right->getSelection()->getPath()),
		);

		return $branches;
	}

	/** Consume a shared batch before starting any independent descendants. */
	private function run(LoadBranch $source): void
	{
		$separate = [];
		if ($source instanceof RelationLoadBranch && ($batches = $source->takeBatches()) !== null) {
			$empty = true;
			foreach ($batches as $rows) {
				$empty = false;
				$source->setRows($rows);
				$this->consume($source, $separate);
				$source->clearRows();
				unset($rows);
			}
			if ($empty) {
				$source->setRows([]);
				$this->consume($source, $separate);
			}
		} else {
			if ($source instanceof RelationLoadBranch && $source->isAwaitingRows()) {
				throw new LoadRuntimeException("Unfinished input for {$source->getLabel()}.");
			}
			$this->consume($source, $separate);
		}
		$source->releaseRows();
		foreach ($separate as $child) {
			$this->resume($child);
			$this->run($child);
		}
	}

	/** @param array<int, RelationLoadBranch> $separate */
	private function consume(LoadBranch $branch, array &$separate): void
	{
		if ($branch instanceof RelationLoadBranch) {
			$branch->consumeRows();
		}
		foreach ($branch->getChildren() as $child) {
			if ($child->hasOwnInput()) {
				$separate[spl_object_id($child)] = $child;

				continue;
			}

			$this->consume($child, $separate);
			$child->releaseRows();
		}
	}

	private function resume(RelationLoadBranch $branch): void
	{
		$id = spl_object_id($branch);
		$work = $this->continuations[$id] ?? null;
		unset($this->continuations[$id]);
		$load = $branch->getLoad();
		for ($pass = 0; $work instanceof Closure; ++$pass) {
			if ($pass === 1024) {
				throw new LoadRuntimeException("Stalled fetch for {$branch->getLabel()}.");
			}
			$work = $work($load);
		}
		if ($work === null) {
			return;
		}
		if (! is_iterable($work)) {
			throw new LoadRuntimeException("Invalid fetch result for {$branch->getLabel()}. Expected rows, a closure or null.");
		}
		if ($branch->hasSuppliedRows()) {
			throw new LoadRuntimeException("Loader supplied and returned rows for {$branch->getLabel()}. Choose one.");
		}
		$branch->setRows($work);
	}

	private function clearInputs(): void
	{
		$this->continuations = [];
		$this->rootBranch->clearInput();
		foreach ($this->branches as $branch) {
			for ($level = $branch; $level !== null; $level = $level->getNext()) {
				$level->clearInput();
			}
		}
	}

	private function reconcileCoverage(): void
	{
		if (! $this->rootBranch->isManaged()) {
			return;
		}
		foreach ($this->branches as $first) {
			for ($branch = $first; $branch !== null; $branch = $branch->getNext()) {
				if (($coverage = $branch->getSliceCoverage()) !== null) {
					$this->reconcileSlices($branch, $coverage);
				}
			}
		}
	}

	private function assertUniqueRootSelectionNames(): void
	{
		$usedNames = [];

		foreach ($this->rootQuery->getSelections()->getAll() as $selection) {
			$expression = $selection->getExpression();
			if ($expression instanceof StarExpression) {
				$source = $expression->getSource();
				$names = $source instanceof SelectQuery && ! $source->isDerivedSource()
					? $source->getCollection()->getVisibleFields()
					: [];
			} elseif ($expression instanceof FieldRef && count($expression->getPath()) > 1) {
				$names = [implode('.', $expression->getPath())];
			} else {
				$names = DerivedOutputColumns::namesForSelection($selection);
			}

			foreach ($names as $name) {
				if (isset($usedNames[$name])) {
					throw UnsupportedQueryException::forQuery($this->rootQuery, sprintf(
						"duplicate root result name '%s' is not supported",
						$name,
					));
				}

				$usedNames[$name] = true;
			}
		}
	}
}
