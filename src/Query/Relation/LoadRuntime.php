<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use Closure;
use InvalidArgumentException;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Query\DerivedOutputColumns;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Join;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Result\FetchedRow;
use ON\Data\Query\Result\WritableResultHandler;
use ON\Data\Query\Schema\QueryRepresentationSchemaCompiler;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationSchema;

/**
 * @phpstan-import-type CollectionObservation from WritableResultHandler
 */
final class LoadRuntime
{
	/**
	 * @var array<string, RelationLoadBranch>
	 */
	private array $branches = [];

	/** @var array<int, Closure(RelationLoadBranch, LoadRuntime): void> */
	private array $continuations = [];

	/** @var array<int, Closure(RelationLoadBranch, array<string, mixed>, ?ResultRecord): ?ResultRecord> */
	private array $collectors = [];

	private bool $prepared = false;

	private RootLoadBranch $rootBranch;

	private RelationOutputProcessor $outputProcessor;

	private FetchMapping $mapping;

	/**
	 * @var list<FetchedRow>|null
	 */
	private ?array $fetchedRows = null;

	/**
	 * Buffered observations keyed by branch + collection object IDs so each
	 * branch produces one entry per collection while multiple branches on the
	 * same collection produce separate entries.
	 *
	 * @var array<string, CollectionObservation>
	 */
	private array $observationBuffers = [];

	/** @var array<int, array{LoadBranch, array<string, true>}> */
	private array $observedFields = [];

	/** @var array<int, array<string, array{CollectionInterface, array<string, string>}>> */
	private array $flatKeys = [];

	public function __construct(
		private readonly SelectQuery $rootQuery,
		private readonly QueryExecutorInterface $executor,
		private readonly ?RepresentationSchema $schema = null,
		private readonly bool $includeIdentity = true,
		private readonly bool $observe = false,
	) {
		$this->rootBranch = new RootLoadBranch($rootQuery);
		$this->outputProcessor = new RelationOutputProcessor($includeIdentity);
		$this->mapping = new FetchMapping();
	}

	/**
	 * Run the separate branch from the known left tuple. The owner here is
	 * only a correlation source, never a confirmed row.
	 * @param list<int|string> $values
	 * @return array{targets: CollectionObservation, observations: list<CollectionObservation>}
	 */
	public static function loadByKey(
		RelationRef $ref,
		array $values,
		QueryExecutorInterface $executor,
	): array {
		$loader = $ref->getLoader();
		$fields = $ref->getRelationPath()->ownerKeyPairing()->getLeftFields();
		if ($fields === [] || count($fields) !== count($values) || ! array_is_list($values)) {
			throw new InvalidArgumentException('Expected the complete, ordered relation key.');
		}
		foreach ($values as $value) {
			if (! is_int($value) && ! is_string($value)) {
				throw new InvalidArgumentException('Expected integer or string relation key components.');
			}
		}
		$query = $ref->getQuery();
		$runtime = new self($query, $executor, $query->projection(), observe: true);
		$branch = new RelationLoadBranch($ref, $runtime->rootBranch, $loader);
		$runtime->prepare($branch);
		if ($branch->isJoinedAttachment()) {
			throw UnsupportedQueryException::forReason('A known owner key requires a separate relation load.');
		}
		$runtime->rootBranch->storeRecord(new ResultRecord(array_combine($fields, $values)));
		$runtime->loadChildBranches($runtime->rootBranch);
		$target = $branch->getCollection();
		$logicalFields = array_flip($target->getFields()->getNames());
		$rows = [];
		foreach ($branch->getRecords() as $record) {
			$rows[] = array_intersect_key($record->values, $logicalFields);
		}

		// This single branch already supplies all target fields in member order.
		// Keep additional loader evidence separate from the requested members.
		$key = $runtime->observationKey($branch, $target);
		$targets = $runtime->observationBuffers[$key];
		unset($runtime->observationBuffers[$key]);
		if ($targets['rows'] !== []) {
			$runtime->observationBuffers[$key] = ['collection' => $target, 'rows' => $targets['rows'], 'slices' => []];
		}
		$targets['rows'] = $rows;

		return [
			'targets' => $targets,
			'observations' => $runtime->getObservations(),
		];
	}

	public function fetchAll(): array
	{
		$this->fetchedRows = null;
		$this->observationBuffers = [];

		if (! $this->rootQuery->needsRowAssemble()) {
			$rows = $this->executor->fetchAll($this->rootQuery);
			if ($this->includeIdentity && $this->schema !== null) {
				$this->fetchedRows = array_map(fn (array $row) => FetchedRow::fromFlat($this->schema, $row), $rows);
			}

			return $rows;
		}

		$this->prepare();
		$rows = $this->executor->fetchAll($this->rootQuery);

		if ($this->rootBranch->getChildren() === []) {
			if ($this->flatKeys !== []) {
				foreach ($rows as $row) {
					$this->observeFlatKeys($this->rootBranch, $row);
				}
			}

			return $this->storeAssembledRows(
				$this->outputProcessor->processRoot($this->rootBranch, $rows),
			);
		}

		return $this->assembleRecords($rows);
	}

	/** @param list<array<string, mixed>> $rows */
	private function assembleRecords(array $rows): array
	{
		foreach ($rows as $row) {
			$this->ingestSqlRow($this->rootBranch, $row);
		}

		$this->loadChildBranches($this->rootBranch);
		$this->finalizeObservations();

		return $this->storeAssembledRows(
			$this->outputProcessor->processRoot($this->rootBranch),
		);
	}

	public function fetchOne(): ?array
	{
		$this->fetchedRows = null;
		$this->observationBuffers = [];

		if (! $this->rootQuery->needsRowAssemble()) {
			$row = $this->executor->fetchOne($this->rootQuery);
			if ($this->includeIdentity && $this->schema !== null && $row !== null) {
				$this->fetchedRows = [FetchedRow::fromFlat($this->schema, $row)];
			}

			return $row;
		}

		$this->prepare();
		$row = $this->executor->fetchOne($this->rootQuery);

		if ($row === null) {
			return null;
		}

		if ($this->rootBranch->getChildren() === []) {
			$this->observeFlatKeys($this->rootBranch, $row);
			$public = $this->storeAssembledRows(
				$this->outputProcessor->processRoot($this->rootBranch, [$row]),
			);

			return $public[0] ?? null;
		}

		$public = $this->assembleRecords($this->rowsForFirstRoot($row));

		return $public[0] ?? null;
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
			if (! $branch->isJoinedAttachment() || ! $branch->returnsMany() || ! $branch->hasQuery() || $branch->getQuery() !== $this->rootQuery) {
				continue;
			}

			$query = $this->rootQuery->copy()->limit(null)->offset(null);
			$columns = $this->rootBranch->getColumns();
			foreach ($this->rootBranch->getCollection()->getPrimaryKey() as $fieldName) {
				$query->where($query->field($fieldName)->eq($firstRow[$columns[$fieldName]]));
			}

			return $this->executor->fetchAll($query);
		}

		return [$firstRow];
	}

	/** @return list<FetchedRow>|null Canonical source values for writable results. */
	public function getFetchedRows(): ?array
	{
		return $this->fetchedRows;
	}

	public function isObserving(): bool
	{
		return $this->observe;
	}

	private function observationKey(LoadBranch $branch, CollectionInterface $collection): string
	{
		$key = spl_object_id($branch) . ':' . spl_object_id($collection);
		$this->observationBuffers[$key] ??= [
			'collection' => $collection,
			'rows' => [],
			'slices' => [],
		];

		return $key;
	}

	/**
	 * @param array<string, mixed> $row logical field => value
	 */
	public function observeRow(
		LoadBranch $branch,
		CollectionInterface $collection,
		array $row,
	): void {
		if (! $this->observe || $row === []) {
			return;
		}

		$key = $this->observationKey($branch, $collection);
		$this->observationBuffers[$key]['rows'][] = $row;
	}

	/**
	 * @param list<string> $fields logical field names
	 * @param list<mixed> $values
	 */
	public function observeSlice(
		RelationLoadBranch $branch,
		CollectionInterface $collection,
		array $fields,
		array $values,
		RelationLoadKnowledge $coverage,
	): void {
		if (! $this->observe || $fields === []) {
			return;
		}

		$key = $this->observationKey($branch, $collection);
		$this->observationBuffers[$key]['slices'][] = [
			'fields' => array_values($fields),
			'values' => array_values($values),
			'coverage' => $coverage,
		];
	}

	/**
	 * Reuse the records already correlated by the loaders, once per branch.
	 * @param list<string> $left
	 * @param list<string> $right
	 */
	public function observeKeys(RelationLoadBranch $branch, array $left, array $right): void
	{
		if (! $this->observe) {
			return;
		}

		foreach ([[$branch->getParent(), $left], [$branch, $right]] as [$source, $fields]) {
			$collection = $source->getCollection();
			$pk = $collection->hasPrimaryKey() ? $collection->getPrimaryKey() : [];
			if ($source !== $branch && array_diff($fields, $pk) === []) {
				continue;
			}
			$id = spl_object_id($source);
			$this->observedFields[$id] ??= [$source, []];
			foreach ([...$pk, ...$fields] as $field) {
				$this->observedFields[$id][1][$field] = true;
			}
		}
	}

	/**
	 * @return list<CollectionObservation>
	 */
	public function getObservations(): array
	{
		return array_values($this->observationBuffers);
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
		if ($this->rootQuery->hasSelectedRelations()) {
			throw RelationSelectionException::iterateNotSupported();
		}

		return $this->executor->iterate($this->rootQuery);
	}

	public function getQueryRelation(RelationLoadBranch $branch): RelationRef
	{
		$parent = $branch->getParent();

		if (! $parent->hasQuery()) {
			throw RelationLoaderException::joinedLoadRequiresParentQuery($branch->getRelationRef());
		}

		$source = $parent->getQueryLocalRelation() ?? $parent->getQuery();
		$relation = $branch->getRelationRef();

		return $source->relation($relation->getDefinition()->getName(), $relation->getAlias());
	}

	public function createQuery(CollectionInterface $collection): SelectQuery
	{
		return $this->rootQuery->related($collection);
	}

	public function targetQuery(RelationLoadBranch $branch, CollectionInterface $target): SelectQuery
	{
		$ref = $branch->getRelationRef();
		$node = $branch->getParent()->getRepresentationSchema()->getRelation($ref->getName());

		return $this->rootQuery->forRelationTarget($ref, $target, $node->getDeferredPaths());
	}

	/**
	 * Correlate using the destination record, even when the reference uses
	 * a hidden alternate key or the entire public selection is nested.
	 * @param list<string> $fields
	 * @return iterable<array{array<string, mixed>, array<string, mixed>}>
	 */
	public function targetRows(SelectQuery $query, array $fields = []): iterable
	{
		$copy = $query->copy();
		$schema = (new QueryRepresentationSchemaCompiler())->compile($copy, forWrite: false);
		$batch = new self($copy, $this->executor, $schema, includeIdentity: false);
		$batch->rootBranch->requireFields($fields);
		$batch->prepare();
		$rows = $batch->assembleRecords($this->executor->fetchAll($copy));
		$records = $batch->rootBranch->getRecords();
		foreach ($rows as $index => $row) {
			yield [$records[$index]->values, $row];
		}
	}

	public function setQueryContext(
		RelationLoadBranch $branch,
		SelectQuery $query,
		QuerySourceInterface $source,
		?RelationRef $queryLocalRelation = null,
	): void {
		$branch->setQueryContext($query, $source, $queryLocalRelation);
	}

	/**
	 * Bind the query root or a join to its structural role. The reader returns logical fields for this occurrence.
	 *
	 * @return Closure(array<string, mixed>): array<string, mixed>
	 */
	public function mapIntermediate(RelationLoadBranch $branch, RelationInterface $role, SelectQuery|Join $source): Closure
	{
		$path = $branch->getRelationRef()->getRelationPath();
		$step = $path->indexOf($role);
		$link = $path->resolveStep($step);
		if ($source->getCollection() !== $link->target) {
			throw new RelationLoaderException("Source does not match the collection at relation step '{$step}'.");
		}
		$identity = $link->target->hasPrimaryKey() ? $link->target->getPrimaryKey() : [];
		$required = $path->observationFields($step);
		$key = $this->mapping->bindIntermediate($branch, $role, $source, $required);

		return function (array $row) use ($branch, $link, $key, $identity): array {
			$values = $this->mapping->extractRow($branch, $row, $key);
			if ($this->observe && $identity !== [] && KeyEncoder::extractTuple($identity, $values) !== null) {
				$this->observeRow($branch, $link->target, $values);
			}

			return $values;
		};
	}

	public function selectAuxiliaryColumn(
		RelationLoadBranch $branch,
		ValueExpressionInterface $expression,
	): string {
		return $this->mapping->allocateColumn($branch->getQuery(), $expression);
	}

	/**
	 * Register how fetched rows for this branch become {@see ResultRecord}s
	 * attached to parent record(s).
	 *
	 * @param RowCollectorInterface|Closure(RelationLoadBranch, array<string, mixed>, ?ResultRecord): ?ResultRecord $collector
	 */
	public function collectWith(RelationLoadBranch $branch, RowCollectorInterface|Closure $collector): void
	{
		$key = $branch->getRelationRef()->getPathKey();

		if ($this->prepared || ($this->branches[$key] ?? null) !== $branch) {
			throw new LoadRuntimeException('Row collectors must be registered during branch setup.');
		}

		$this->collectors[spl_object_id($branch)] = $this->normalizeCollector($collector);
	}

	/**
	 * Register deferred work during loader setup. It runs after the parent rows
	 * are loaded and before this branch's descendants load.
	 *
	 * @param Closure(RelationLoadBranch, LoadRuntime): void $load
	 */
	public function continueWith(RelationLoadBranch $branch, Closure $load): void
	{
		$key = $branch->getRelationRef()->getPathKey();
		if ($this->prepared || ($this->branches[$key] ?? null) !== $branch) {
			throw new LoadRuntimeException('Deferred loader work must be registered during branch setup.');
		}

		$id = spl_object_id($branch);
		if (isset($this->continuations[$id])) {
			throw new LoadRuntimeException(sprintf("Deferred loader work already exists for relation '%s'.", $key));
		}

		$this->continuations[$id] = $load;
	}

	/**
	 * Execute a query for $branch and ingest every returned row through $collector
	 * (or the collector registered via {@see collectWith()}).
	 *
	 * @param RowCollectorInterface|Closure(RelationLoadBranch, array<string, mixed>, ?ResultRecord): ?ResultRecord|null $collector
	 */
	public function execute(
		RelationLoadBranch $branch,
		SelectQuery $query,
		RowCollectorInterface|Closure|null $collector = null,
	): void {
		$this->ingest($branch, $this->executor->fetchAll($query), $collector);
	}

	/**
	 * Ingest raw rows from any source (SQL query, cache, external service) for
	 * $branch through $collector (or the collector registered via {@see collectWith()}).
	 *
	 * @param iterable<array<string, mixed>> $rows
	 * @param RowCollectorInterface|Closure(RelationLoadBranch, array<string, mixed>, ?ResultRecord): ?ResultRecord|null $collector
	 */
	public function ingest(
		RelationLoadBranch $branch,
		iterable $rows,
		RowCollectorInterface|Closure|null $collector = null,
	): void {
		$resolvedCollector = $collector !== null ? $this->normalizeCollector($collector) : null;

		foreach ($rows as $row) {
			$this->ingestSqlRow($branch, $row, null, $resolvedCollector);
		}
	}

	public function getLoadStrategy(RelationLoadBranch $branch): LoadStrategy
	{
		$explicit = $branch->getRelationRef()->getStrategy();

		if ($explicit !== null) {
			return $explicit;
		}

		$default = $branch->getLoader()->getDefaultLoadStrategy();

		if ($default === LoadStrategy::JOIN && ! $branch->getParent()->hasQuery()) {
			return LoadStrategy::SEPARATE_QUERY;
		}

		return $default;
	}

	/**
	 * @param array{0: list<array<string, mixed>>, 1: list<FetchedRow>|null} $assembled
	 * @return list<array<string, mixed>>
	 */
	private function storeAssembledRows(array $assembled): array
	{
		[$public, $this->fetchedRows] = $assembled;

		return $public;
	}

	private function prepare(?RelationLoadBranch $knownBranch = null): void
	{
		if ($this->prepared) {
			return;
		}

		$schema = $this->schema ?? throw LoadRuntimeException::schemaMissing();

		$this->assertUniqueRootSelectionNames();
		$this->rootBranch->requirePrimaryKey();
		if ($knownBranch !== null) {
			$this->branches[$knownBranch->getRelationRef()->getPathKey()] = $knownBranch;
		} else {
			$this->createBranches();
		}
		$branches = $this->relationBranchesByDepth();
		$bound = $this->bindBranches($schema, $branches);
		$this->configureBranches($branches);
		$this->planColumns($schema, $bound);
		if ($this->observe) {
			foreach ([$this->rootBranch, ...$bound] as $branch) {
				$keys = $this->mapping->planFlatKeys($branch);
				if ($keys !== []) {
					$this->flatKeys[spl_object_id($branch)] = $keys;
				}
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
				: $this->branches[$parentRef->getPathKey()] ?? throw LoadRuntimeException::parentBranchMissing($relation);

			$this->branches[$key] = new RelationLoadBranch($relation, $parent, $relation->getLoader());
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
			$ref = $branch->getRelationRef();
			$parentSchema = $parent->getRepresentationSchema();
			if (! $parentSchema->hasRelation($ref->getName())) {
				throw LoadRuntimeException::schemaNodeMissing($ref->getPath());
			}
			$node = $parentSchema->getRelation($ref->getName());
			$relationPath = $node->getRelationPath();
			$parent->requireFields($relationPath->inputFields());
			if ($node->hasFixedSchema()) {
				$branch->setRepresentationSchema($node->getRelatedSchema());
				$branch->requireFields($relationPath->resultFields());
				$bound[] = $branch;
			}
		}

		return $bound;
	}

	/** @param list<RelationLoadBranch> $branches */
	private function configureBranches(array $branches): void
	{
		foreach ($branches as $branch) {
			$branch->getLoader()->load($branch, $this);

			if (! $branch->hasQuery() && ! isset($this->continuations[spl_object_id($branch)])) {
				throw LoadRuntimeException::queryNotConfigured($branch->getRelationRef());
			}

			if ($branch->hasQuery() && $branch->getQuery()->getCollection()->getName() === '') {
				throw LoadRuntimeException::queryNotConfigured($branch->getRelationRef());
			}

			if ($branch->isJoinedAttachment() && ! isset($this->collectors[spl_object_id($branch)])) {
				throw LoadRuntimeException::collectorNotConfigured($branch->getRelationRef());
			}
		}
	}

	/** @param list<RelationLoadBranch> $relationBranches */
	private function planColumns(RepresentationSchema $rootSchema, array $relationBranches): void
	{
		$this->mapping->planBranch($this->rootBranch, $rootSchema, $this->includeIdentity);

		foreach ($relationBranches as $branch) {
			if ($branch->hasQuery()) {
				$this->mapping->planBranch($branch, $branch->getRepresentationSchema(), $this->includeIdentity);
			} else {
				$branch->setFetchMapping($this->mapping);
			}
		}

		$this->mapping->planRequiredFields($this->rootBranch);

		foreach ($relationBranches as $branch) {
			if ($branch->hasQuery()) {
				$this->mapping->planRequiredFields($branch);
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
			static fn (RelationLoadBranch $left, RelationLoadBranch $right): int => count($left->getRelationRef()->getPath()) <=> count($right->getRelationRef()->getPath()),
		);

		return $branches;
	}

	/**
	 * Ingest one row for $branch and recursively ingest any joined children.
	 *
	 * @param array<string, mixed> $sqlRow
	 * @param (Closure(RelationLoadBranch, array<string, mixed>, ?ResultRecord): ?ResultRecord)|null $collectorOverride
	 */
	private function ingestSqlRow(
		LoadBranch $branch,
		array $sqlRow,
		?ResultRecord $joinedParent = null,
		?Closure $collectorOverride = null,
	): ?ResultRecord {
		if ($branch instanceof RelationLoadBranch) {
			$collector = $collectorOverride
				?? $this->collectors[spl_object_id($branch)]
				?? throw LoadRuntimeException::collectorNotConfigured($branch->getRelationRef());

			$record = $collector($branch, $sqlRow, $joinedParent);
		} else {
			$record = $branch->ingestRecord($branch->extractRow($sqlRow));
		}

		if ($record === null) {
			return null;
		}

		if ($this->flatKeys !== []) {
			$this->observeFlatKeys($branch, $sqlRow);
		}
		foreach ($branch->getChildren() as $child) {
			if (! $child->isJoinedAttachment()) {
				continue;
			}

			$this->ingestSqlRow($child, $sqlRow, $record);
		}

		return $record;
	}

	/**
	 * @param RowCollectorInterface|Closure(RelationLoadBranch, array<string, mixed>, ?ResultRecord): ?ResultRecord $collector
	 * @return Closure(RelationLoadBranch, array<string, mixed>, ?ResultRecord): ?ResultRecord
	 */
	private function normalizeCollector(RowCollectorInterface|Closure $collector): Closure
	{
		return $collector instanceof RowCollectorInterface
			? $collector->collect(...)
			: $collector;
	}

	private function loadChildBranches(LoadBranch $parent): void
	{
		foreach ($parent->getChildren() as $child) {
			$load = $this->continuations[spl_object_id($child)] ?? null;
			if ($load !== null) {
				$load($child, $this);
			}

			$this->loadChildBranches($child);
		}
	}

	private function observeFlatKeys(LoadBranch $branch, array $sqlRow): void
	{
		foreach ($this->flatKeys[spl_object_id($branch)] ?? [] as [$collection, $columns]) {
			$row = [];
			foreach ($columns as $name => $alias) {
				if (! array_key_exists($alias, $sqlRow)) {
					continue 2;
				}
				$row[$name] = $sqlRow[$alias];
			}
			if (KeyEncoder::extractTuple($collection->getPrimaryKey(), $row) !== null) {
				$this->observeRow($branch, $collection, $row);
			}
		}
	}

	private function finalizeObservations(): void
	{
		foreach ($this->observedFields as [$branch, $fields]) {
			foreach ($branch->getRecords() as $record) {
				$row = [];
				foreach ($fields as $field => $_) {
					if (array_key_exists($field, $record->values)) {
						$row[$field] = $record->values[$field];
					}
				}
				$this->observeRow($branch, $branch->getCollection(), $row);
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
