<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use Closure;
use InvalidArgumentException;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\DerivedOutputColumns;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Result\FetchedRow;
use ON\Data\Query\Result\WritableResultHandler;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\SourceMap;
use ON\Data\Record\Record;
use ON\Data\Record\RecordRead;
use ON\Data\Schema\AbstractRelationNode;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RelationNode;
use ON\Data\Schema\RepresentationSchema;
use stdClass;
use Throwable;

/**
 * @phpstan-import-type CollectionObservation from WritableResultHandler
 */
final class LoadRuntime
{
	/**
	 * @var array<string, Load>
	 */
	private array $branches = [];

	/** @var array<int, Closure> */
	private array $continuations = [];

	private bool $prepared = false;

	private RootLoadBranch $rootBranch;

	private FetchMapping $mapping;

	/**
	 * Buffered observations keyed by branch + collection object IDs so each
	 * branch produces one entry per collection while multiple branches on the
	 * same collection produce separate entries.
	 *
	 * @var array<string, CollectionObservation>
	 */
	private array $observationBuffers = [];

	/** @var array<int, array<string, array{CollectionInterface, array<string, string>}>> */
	private array $flatKeys = [];

	private readonly SelectQuery $rootQuery;

	public function __construct(
		SelectQuery $rootQuery,
		private readonly QueryExecutorInterface $executor,
		private readonly ?RepresentationSchema $schema = null,
		private readonly bool $includeIdentity = true,
		private readonly bool $observe = false,
		private readonly ?RecordRead $read = null,
	) {
		$this->rootQuery = $rootQuery->forExecution($executor);
		$this->rootBranch = new RootLoadBranch($this->rootQuery, $read);
		$this->mapping = new FetchMapping();
	}

	/**
	 * Run the separate branch from the known left tuple. The owner here is
	 * only a correlation source, never a confirmed row.
	 * @param list<int|string> $values
	 * @return array{members: list<Record>, coverage: RelationLoadKnowledge}|array{targets: CollectionObservation, observations: list<CollectionObservation>, coverage: RelationLoadKnowledge}
	 */
	public static function loadByKey(
		RelationRef $ref,
		array $values,
		QueryExecutorInterface $executor,
		?RecordRead $read = null,
	): array {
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
		$runtime = new self($query, $executor, $query->projection(), observe: true, read: $read);
		if ($query !== $runtime->rootQuery) {
			$ref = SourceMap::of($query, $runtime->rootQuery)->remap($ref);
			assert($ref instanceof RelationRef);
		}
		$branch = new Load($ref, $runtime->rootBranch, $ref->getLoader(), $runtime);

		try {
			$runtime->prepare($branch);
			if ($branch->isJoinedAttachment()) {
				throw UnsupportedQueryException::forReason('A known owner key requires a separate relation load.');
			}
			$owner = $runtime->rootBranch->seed(array_combine($fields, $values));
			$runtime->run($runtime->rootBranch);
			$runtime->finalizeObservations($branch->result);
			$coverage = $branch->coverage($owner);
		} finally {
			$runtime->clearInputs();
			$runtime->rootBranch->releaseSelections();
		}
		if ($read !== null) {
			return ['members' => $branch->result->getRecords(), 'coverage' => $coverage];
		}

		$target = $branch->result->getCollection();
		$rows = [];
		foreach ($branch->result->getRecords() as $record) {
			$rows[] = $record->fields();
		}

		// This single branch already supplies all target fields in member order.
		// Keep additional loader evidence separate from the requested members.
		$key = $runtime->observationKey($branch->result, $target);
		$targets = $runtime->observationBuffers[$key];
		unset($runtime->observationBuffers[$key]);
		if ($targets['rows'] !== []) {
			$runtime->observationBuffers[$key] = ['collection' => $target, 'rows' => $targets['rows'], 'slices' => []];
		}
		$targets['rows'] = $rows;

		return [
			'targets' => $targets,
			'coverage' => $coverage,
			'observations' => $runtime->getObservations(),
		];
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

	/**
	 * Execute a managed store-backed read, binding contextual selections directly
	 * onto canonical records without building FetchedRow wrappers.
	 *
	 * @param list<array{Record, object}> $roots Populated before each row is yielded.
	 * @return iterable<int, array<string, mixed>>
	 */
	public function fetchBound(bool $single, array &$roots): iterable
	{
		try {
			return $this->readBound($single, $roots);
		} catch (Throwable $failure) {
			$this->rootBranch->releaseSelections();

			throw $failure;
		} finally {
			$this->clearInputs();
		}
	}

	/** @internal Release temporary execution contexts after attachment completes. */
	public function releaseSelections(): void
	{
		$this->rootBranch->releaseSelections();
	}

	/**
	 * @param list<array{Record, object}> $roots
	 * @return iterable<int, array<string, mixed>>
	 */
	private function readBound(bool $single, array &$roots): iterable
	{
		$this->observationBuffers = [];
		$assemble = $this->rootQuery->needsRowAssemble();
		if ($assemble) {
			$this->prepare();
		}

		if ($single) {
			$row = $this->executor->fetchOne($this->rootQuery);
			$rows = $row === null ? [] : ($assemble ? $this->rowsForFirstRoot($row) : [$row]);
		} else {
			$rows = $this->executor->fetchAll($this->rootQuery);
		}

		if (! $assemble) {
			return $this->bindFlatRows($rows, $roots);
		}

		if ($this->rootBranch->getChildren() !== []) {
			$this->rootBranch->setRows($rows);
			unset($rows, $row);
			foreach ($this->rootBranch->getRows() as $rawRow) {
				[$fields, $extras] = $this->mapping->splitRow($this->rootBranch, $rawRow);
				$this->rootBranch->ingestRecord($fields, extras: $extras);
				$this->observeFlatKeys($this->rootBranch, $rawRow);
			}
			unset($rawRow);
			$this->run($this->rootBranch);
			$this->finalizeObservations();

			return (new RelationOutputProcessor())->bindRoot($this->rootBranch, null, $roots);
		}

		if ($this->flatKeys !== []) {
			foreach ($rows as $flatRow) {
				$this->observeFlatKeys($this->rootBranch, $flatRow);
			}
		}

		return (new RelationOutputProcessor())->bindRoot($this->rootBranch, $rows, $roots);
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @param list<array{Record, object}> $roots
	 * @return iterable<int, array<string, mixed>>
	 */
	private function bindFlatRows(array $rows, array &$roots): iterable
	{
		$schema = $this->schema ?? throw LoadRuntimeException::schemaMissing();
		$read = $this->read ?? throw LoadRuntimeException::schemaMissing();
		$representedKey = $schema->getRepresentedSourceKey();
		$defaultCtx = $this->rootBranch->readContext();
		$processor = new RelationOutputProcessor();

		foreach ($rows as $row) {
			$sources = [];
			foreach ($schema->getSources() as $source) {
				foreach ($source->getFields() as $field) {
					$path = $field->getPath();
					if (array_key_exists($path, $row)) {
						FetchedRow::capture($sources, $field, $row[$path]);
					}
				}
			}
			$computed = [];
			foreach ($schema->getExpressions() as $expression) {
				$path = $expression->getPath();
				if (array_key_exists($path, $row)) {
					$computed[$path] = $row[$path];
				}
			}

			$records = FetchedRow::resolveSources($read, $schema, $sources);
			$record = $records[$representedKey];
			$entry = [
				'fields' => FetchedRow::observedBindings($read, $schema, $records),
				'sources' => $records,
			];
			if ($computed !== []) {
				$entry['values'] = $computed;
			}
			$ctx = $defaultCtx;
			$existing = $record->context($ctx);
			if ($existing !== null && $existing !== $entry) {
				$ctx = new stdClass();
			}
			$record->setContext($ctx, $entry);
			$roots[] = [$record, $ctx];

			yield $processor->materialize($schema, $record, $ctx);
		}
	}

	/**
	 * @param list<FetchedRow>|null $fetched Writable callers collect sources before each row is mapped.
	 * @return iterable<int, array<string, mixed>>
	 */
	public function fetchRows(bool $single, ?array &$fetched = null): iterable
	{
		try {
			return $this->read($single, $fetched);
		} catch (Throwable $failure) {
			$this->rootBranch->releaseSelections();

			throw $failure;
		} finally {
			$this->clearInputs();
		}
	}

	private function read(bool $single, ?array &$fetched): iterable
	{
		$this->observationBuffers = [];
		$assemble = $this->rootQuery->needsRowAssemble();
		if ($assemble) {
			$this->prepare();
		}

		if ($single) {
			$row = $this->executor->fetchOne($this->rootQuery);
			$rows = $row === null ? [] : ($assemble ? $this->rowsForFirstRoot($row) : [$row]);
		} else {
			$rows = $this->executor->fetchAll($this->rootQuery);
		}

		if (! $assemble) {
			if ($fetched !== null && $this->schema !== null) {
				foreach ($rows as $row) {
					$fetched[] = FetchedRow::fromFlat($this->schema, $row, read: $this->read);
				}
			}

			return $rows;
		}

		if ($this->rootBranch->getChildren() !== []) {
			$this->rootBranch->setRows($rows);
			unset($rows, $row);

			return $this->assembleRecords($fetched);
		}

		if ($this->flatKeys !== []) {
			foreach ($rows as $row) {
				$this->observeFlatKeys($this->rootBranch, $row);
			}
		}

		return (new RelationOutputProcessor())->processRoot($this->rootBranch, $rows, $fetched);
	}

	private function assembleRecords(?array &$fetched = null): iterable
	{
		foreach ($this->rootBranch->getRows() as $row) {
			[$fields, $extras] = $this->mapping->splitRow($this->rootBranch, $row);
			$this->rootBranch->ingestRecord($fields, extras: $extras);
			$this->observeFlatKeys($this->rootBranch, $row);
		}
		unset($row);
		$this->run($this->rootBranch);
		$this->finalizeObservations();

		return (new RelationOutputProcessor())->processRoot($this->rootBranch, null, $fetched);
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
			if (! $branch->isJoinedAttachment() || ! $branch->returnsMany() || $branch->getQuery() !== $this->rootQuery) {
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
	private function observeRow(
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

	private function observeSlices(Load $branch, RelationLoadKnowledge $coverage): void
	{
		$pair = $branch->keys();
		$references = $branch->parent->getDistinctKeyValues($pair->getLeftFields());
		if ($references === []) {
			return;
		}
		$slices = [];
		foreach ($references as $reference) {
			$slices[] = [
				'fields' => $pair->getRightFields(),
				'values' => array_values($reference),
				'coverage' => $coverage,
			];
		}
		if ($this->read !== null) {
			$this->read->store->reconcileRead($branch->getCollection(), $branch->getRecords(), $slices);

			return;
		}
		$key = $this->observationKey($branch, $branch->getCollection());
		$this->observationBuffers[$key]['slices'] = $slices;
	}

	/** Observe the private keys needed to navigate the links touching this level. */
	private function observeKeys(LoadBranch $branch): void
	{
		$collection = $branch->getCollection();
		if (! $collection->hasPrimaryKey()) {
			return;
		}
		$pk = $collection->getPrimaryKey();
		$fields = $branch instanceof Load ? $branch->pairing?->getRightFields() ?? [] : [];
		foreach ($branch->getChildren() as $child) {
			if ($child->pairing !== null) {
				array_push($fields, ...array_diff($child->pairing->getLeftFields(), $pk));
			}
		}
		if ($fields === []) {
			return;
		}
		$fields = array_unique([...$pk, ...$fields]);
		foreach ($branch->getRecords() as $record) {
			$values = $record->fields();
			$row = [];
			foreach ($fields as $field) {
				$row[$field] = $values[$field];
			}
			$this->observeRow($branch, $collection, $row);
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

	/**
	 * @internal Correlate using the destination record, even when the reference uses
	 * a hidden alternate key or the entire public selection is nested.
	 * @param list<string> $fields
	 * @return iterable<array{array<string, mixed>, array<string, mixed>}>
	 */
	public function targetRows(array $fields): iterable
	{
		$this->rootBranch->requireFields($fields);

		try {
			$this->prepare();
			$this->rootBranch->setRows($this->executor->fetchAll($this->rootQuery));
			$rows = $this->assembleRecords();
		} finally {
			$this->clearInputs();
		}
		$records = $this->rootBranch->getRecords();
		foreach ($rows as $index => $row) {
			yield [$records[$index]->fields(), $row];
		}
	}

	private function prepare(?Load $knownBranch = null): void
	{
		if ($this->prepared) {
			return;
		}

		$schema = $this->schema ?? throw LoadRuntimeException::schemaMissing();

		$this->assertUniqueRootSelectionNames();
		$this->rootBranch->requirePrimaryKey();
		if ($knownBranch !== null) {
			$this->branches[$knownBranch->selection->getPathKey()] = $knownBranch;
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
				: $this->branches[$parentRef->getPathKey()]->result ?? throw LoadRuntimeException::parentBranchMissing($relation);

			$this->branches[$key] = new Load($relation, $parent, $relation->getLoader(), $this);
		}
	}

	/**
	 * @param list<Load> $branches
	 * @return list<Load> Branches with a projection ready to plan.
	 */
	private function bindBranches(RepresentationSchema $schema, array $branches): array
	{
		$bound = [];
		$this->rootBranch->setRepresentationSchema($schema);
		foreach ($branches as $branch) {
			$parent = $branch->parent;
			$ref = $branch->selection;
			$parentSchema = $parent->getRepresentationSchema();
			$node = $parentSchema->getNodes()[$ref->getName()] ?? null;
			if (! $node instanceof AbstractRelationNode) {
				throw LoadRuntimeException::schemaNodeMissing($ref->getPath());
			}
			if (! $node instanceof RelationNode) {
				$parent->requireFields($node->getRelationPath()->inputFields());

				continue;
			}

			for ($level = $branch; $level !== null; $level = $level->next) {
				$level->setRepresentationSchema($node->getRelatedSchema());
				if ($level->getCollection()->hasPrimaryKey()) {
					$level->requirePrimaryKey();
				}
				if (($pair = $level->pairing) !== null) {
					$level->parent->requireFields($pair->getLeftFields());
					$level->requireFields($pair->getRightFields());
				}
			}
			$bound[] = $branch->result;
		}

		return $bound;
	}

	/** @param list<Load> $branches */
	private function configureBranches(array $branches): void
	{
		foreach ($branches as $first) {
			for ($branch = $first; $branch !== null; $branch = $branch->next) {
				$work = $branch->prepare();
				if ($work !== null) {
					$this->continuations[spl_object_id($branch)] = $work;
				}
				if ($branch === $first && $branch->selection->getStrategy() === LoadStrategy::JOIN && ! $branch->isJoinedAttachment()) {
					throw RelationLoaderException::joinedLoadingNotImplemented($branch->selection);
				}
			}
		}
	}

	/** @param list<Load> $relationBranches */
	private function planColumns(RepresentationSchema $rootSchema, array $relationBranches): void
	{
		$this->mapping->planBranch($this->rootBranch, $rootSchema, $this->includeIdentity);

		foreach ($relationBranches as $branch) {
			$this->mapping->planBranch($branch, $branch->getRepresentationSchema(), $this->includeIdentity);
		}

		$this->mapping->planRequiredFields($this->rootBranch);

		foreach ($relationBranches as $branch) {
			for ($level = $branch->first; $level !== null; $level = $level->next) {
				if ($this->mapping->isMapped($level)) {
					$this->mapping->planRequiredFields($level);
				}
			}
		}
	}

	/**
	 * @return list<Load>
	 */
	private function relationBranchesByDepth(): array
	{
		$branches = array_values($this->branches);
		usort(
			$branches,
			static fn (Load $left, Load $right): int => count($left->selection->getPath()) <=> count($right->selection->getPath()),
		);

		return $branches;
	}

	/** Consume a shared batch before starting any independent descendants. */
	private function run(LoadBranch $source): void
	{
		$separate = [];
		foreach ($source->batches() as $_) {
			$this->consume($source, $separate);
		}
		$source->releaseRows();
		foreach ($separate as $child) {
			$this->resume($child);
			$this->run($child);
		}
	}

	/** @param array<int, Load> $separate */
	private function consume(LoadBranch $branch, array &$separate): void
	{
		if ($branch instanceof Load) {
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

	private function resume(Load $load): void
	{
		$id = spl_object_id($load);
		$work = $this->continuations[$id] ?? null;
		unset($this->continuations[$id]);
		for ($pass = 0; $work instanceof Closure; ++$pass) {
			if ($pass === 1024) {
				throw new LoadRuntimeException("Stalled fetch for {$load->label()}.");
			}
			$work = $work($load);
		}
		if ($work === null) {
			return;
		}
		if (! is_iterable($work)) {
			throw new LoadRuntimeException("Invalid fetch result for {$load->label()}. Expected rows, a closure or null.");
		}
		if ($load->hasSuppliedRows()) {
			throw new LoadRuntimeException("Loader supplied and returned rows for {$load->label()}. Choose one.");
		}
		$load->setRows($work);
	}

	private function clearInputs(): void
	{
		$this->continuations = [];
		$this->rootBranch->clearInput();
		foreach ($this->branches as $branch) {
			for ($level = $branch; $level !== null; $level = $level->next) {
				$level->clearInput();
			}
		}
	}

	/** @var list<array{LoadBranch, Record, CollectionInterface, array}> */
	private array $flatRows = [];

	/** @internal */
	public function observeFlatKeys(LoadBranch $branch, array $sqlRow, ?Record $record = null): void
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
				if ($this->read !== null) {
					$this->read->add($collection, $row);
				} elseif ($record === null) {
					$this->observeRow($branch, $collection, $row);
				} else {
					$this->flatRows[] = [$branch, $record, $collection, $row];
				}
			}
		}
	}

	private function finalizeObservations(?Load $knownTarget = null): void
	{
		if (! $this->observe) {
			return;
		}
		foreach ($this->flatRows as [$branch, $record, $collection, $row]) {
			if ($branch->contains($record)) {
				$this->observeRow($branch, $collection, $row);
			}
		}
		$this->flatRows = [];
		if ($this->read === null && $knownTarget === null) {
			$this->observeKeys($this->rootBranch);
		}
		foreach ($this->branches as $first) {
			for ($branch = $first; $branch !== null; $branch = $branch->next) {
				if (($coverage = $branch->sliceCoverage()) !== null) {
					$this->observeSlices($branch, $coverage);
				}
				if ($this->read === null && $branch !== $knownTarget && $branch->selection->getRelationPath()->destination !== null) {
					$this->observeKeys($branch);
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
