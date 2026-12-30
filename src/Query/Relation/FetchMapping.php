<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Mapper\Support\CompiledArrayPaths;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Expression\AggregateExpression;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\SourceMap;
use ON\Data\Record\Record;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\ExpressionNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RepresentationNodeInterface;
use ON\Data\Schema\RepresentationSchema;

/**
 * Plan statement sources and selections for one fetch. Compile each branch's
 * destinations within a shared SQL row through {@see FetchColumns}.
 */
final class FetchMapping
{
	/** @var array<int, SelectQuery|RelationRef> Statement root or joined relation for each mapped level. */
	private array $bindings = [];

	/** @var array<int, FetchColumns> */
	private array $columns = [];

	/** @var array<int, array<string, array{CollectionInterface, array<string, string>}>> */
	private array $flatKeys = [];

	/** @internal */
	public function getColumns(LoadBranch $branch): FetchColumns
	{
		return $this->columns[spl_object_id($branch)] ??= new FetchColumns();
	}

	/** @internal */
	public function bind(RelationLoadBranch $load, QuerySourceInterface $source): void
	{
		$query = $source->getQuery();
		$actual = $source instanceof RelationRef ? $source->getJoinedSource() : $source;
		if ($load->getFetchMapping() !== $this || $this->isMapped($load)
			|| $actual->getQuery() !== $query || $actual->getCollection() !== $load->getCollection()) {
			throw new RelationLoaderException("Invalid or duplicate query source for {$load->getLabel()}.");
		}

		if (! $source instanceof SelectQuery && ! $source instanceof RelationRef) {
			$source = new RelationRef($query, $load->getRelation(), alias: $load === $load->getFirst() ? $load->getSelection()->getAlias() : null);
			$source->setJoinedSource($actual);
		}
		$this->bindings[spl_object_id($load)] = $source;
	}

	public function isMapped(LoadBranch $level): bool
	{
		return $level instanceof RootLoadBranch || isset($this->bindings[spl_object_id($level)]);
	}

	public function getAnchor(LoadBranch $level): SelectQuery|RelationRef
	{
		return $level instanceof RootLoadBranch ? $level->getProjectionLevel()
			: $this->bindings[spl_object_id($level)] ?? throw new RelationLoaderException("No SQL source for {$level->getLabel()}.");
	}

	public function getSource(LoadBranch $level): QuerySourceInterface
	{
		$anchor = $this->getAnchor($level);

		return $anchor instanceof RelationRef ? $anchor->getJoinedSource() : $anchor;
	}

	public function getQuery(LoadBranch $branch): SelectQuery
	{
		return $this->getAnchor($branch)->getQuery();
	}

	public function isJoinedAttachment(RelationLoadBranch $branch): bool
	{
		$parent = $branch->getParent();

		return $this->isMapped($branch)
			&& $this->isMapped($parent)
			&& $this->getAnchor($branch)->getQuery() === $this->getAnchor($parent)->getQuery();
	}

	public function getQueryRelation(RelationLoadBranch $branch): RelationRef
	{
		$parent = $branch->getParent();
		if (! $this->isMapped($parent)) {
			throw RelationLoaderException::joinedLoadRequiresParentQuery($branch->getSelection());
		}

		$anchor = $this->getAnchor($parent);
		if ($branch !== $branch->getFirst()) {
			return new RelationRef($anchor->getQuery(), $branch->getRelation(), $anchor instanceof RelationRef ? $anchor : null);
		}

		return $anchor->relation($branch->getRelation()->getName(), $branch->getSelection()->getAlias());
	}

	/** @return array{array, array}|null */
	public function extractRow(RelationLoadBranch $branch, array $row): ?array
	{
		return $this->getColumns($branch)->extractMappedRow(
			$row,
			$branch->getCollection(),
			$this->isJoinedAttachment($branch),
			$branch->getLabel(),
		);
	}

	private int $nextAlias = 0;

	/**
	 * @var array<int, SelectQuery>
	 */
	private array $queries = [];

	/**
	 * Allocated SQL expressions per query: [queryId][sqlAlias] => expression.
	 *
	 * @var array<int, array<string, ValueExpressionInterface>>
	 */
	private array $expressionsByQuery = [];

	/** @var array<int, array<string, QuerySourceInterface>> SQL sources by branch and intermediate role. */
	private array $sources = [];

	/** @var array<int, CompiledArrayPaths> Per-item values can vary across links to the same target. */
	private array $itemExpressions = [];

	/** @return array<string, mixed> */
	public function getItemExpressions(RelationLoadBranch $branch, array $row): array
	{
		$plan = $this->itemExpressions[spl_object_id($branch)] ?? null;

		return $plan?->expand($row) ?? [];
	}

	public function getSourceMap(LoadBranch $branch, ?QuerySourceInterface $origin = null): SourceMap
	{
		$level = $branch->getProjectionLevel();
		$target = $this->getAnchor($branch);
		$map = SourceMap::of($level, $target);
		if ($origin !== null && $origin !== $level) {
			$map = $map->with($origin, $target);
		}
		if (! $branch instanceof RelationLoadBranch) {
			return $map;
		}
		for ($part = $branch->getFirst(); $part !== $branch; $part = $part->getNext()) {
			if (! $this->isMapped($part) || $this->getAnchor($part)->getQuery() !== $this->getAnchor($branch)->getQuery()) {
				continue;
			}
			$role = $part->getRelation();
			$source = $this->getSource($part);
			$map = $map->withIntermediate($level, $role, $source);
			if ($origin !== null && $origin !== $level) {
				$map = $map->withIntermediate($origin, $role, $source);
			}
		}

		return $map;
	}

	/** @var array<int, array<string, array<string, string>>> Flat join columns by branch, source and field. */
	private array $flatColumns = [];

	/**
	 * Planned per-branch scalar work, avoiding per-row node classification.
	 *
	 * @var array<int, array{fields: list<FieldNode>, expressions: list<ExpressionNode>, computed: list<ComputedNode>, hasComputed: bool}>
	 */
	private array $branchPlans = [];

	/**
	 * @internal
	 * @return array{fields: list<FieldNode>, expressions: list<ExpressionNode>, computed: list<ComputedNode>, hasComputed: bool}
	 */
	public function getBranchPlan(LoadBranch $branch): array
	{
		return $this->branchPlans[spl_object_id($branch)] ?? [
			'fields' => [],
			'expressions' => [],
			'computed' => [],
			'hasComputed' => false,
		];
	}

	/** @internal Whether this branch or any fixed descendant branch evaluates a ComputedNode. */
	public function branchHasComputed(LoadBranch $branch): bool
	{
		return $this->branchPlans[spl_object_id($branch)]['hasComputed'] ?? false;
	}

	/**
	 * Propagate computed-node presence from child branches to ancestors once after planning.
	 *
	 * @internal
	 * @param list<RelationLoadBranch> $relationBranches Ordered shallowest-first.
	 */
	public function finalizeComputedFlags(array $relationBranches): void
	{
		for ($i = count($relationBranches) - 1; $i >= 0; --$i) {
			$branch = $relationBranches[$i];
			if (! $this->branchHasComputed($branch)) {
				continue;
			}
			$parent = $branch->getFirst()->getParent();
			$parentId = spl_object_id($parent);
			if (isset($this->branchPlans[$parentId])) {
				$this->branchPlans[$parentId]['hasComputed'] = true;
			} else {
				$this->branchPlans[$parentId] = [
					'fields' => [],
					'expressions' => [],
					'computed' => [],
					'hasComputed' => true,
				];
			}
		}
	}

	public function planBranch(
		LoadBranch $branch,
		RepresentationSchema $schema,
	): void {
		$branch->setRepresentationSchema($schema);
		$branch->setFetchMapping($this);
		if ($this->isMapped($branch)) {
			$query = $this->getAnchor($branch)->getQuery();
			$queryId = spl_object_id($query);
			$this->queries[$queryId] ??= $query;
			$this->expressionsByQuery[$queryId] ??= [];
		}

		$itemPaths = [];
		$fields = [];
		$expressions = [];
		$computed = [];
		foreach ($schema->getNodes(flatten: true, includeImplicit: true) as $node) {
			if ($node instanceof ComputedNode) {
				foreach ($node->getInputFields() as $inputField) {
					$this->planField($branch, $inputField, private: true);
				}
				$computed[] = $node;

				continue;
			}

			if ($node instanceof FieldNode) {
				if (! $branch->isManaged() && $node->isImplicit()) {
					continue;
				}

				$this->planField($branch, $node, private: false);
				$fields[] = $node;

				continue;
			}

			if ($node instanceof ExpressionNode) {
				if (! $this->isMapped($branch)) {
					throw new RelationLoaderException("Expression '{$node->getPath()}' requires a query source.");
				}
				$alias = $this->planExpression($branch, $node);
				if ($alias === null) {
					continue;
				}
				$expressions[] = $node;
				if ($schema->getRepresentedPath() !== [] && $schema->getSource([]) !== null) {
					$itemPaths[$alias] = [$node->getPath()];
				} else {
					$this->getColumns($branch)->project($node->getPath(), $alias);
				}
			}
		}
		if ($itemPaths !== []) {
			$this->itemExpressions[spl_object_id($branch)] = new CompiledArrayPaths($itemPaths);
		}
		$this->branchPlans[spl_object_id($branch)] = [
			'fields' => $fields,
			'expressions' => $expressions,
			'computed' => $computed,
			'hasComputed' => $computed !== [],
		];
	}

	public function planRequiredFields(LoadBranch $branch): void
	{
		$branch->setFetchMapping($this);

		foreach ($branch->getRequiredFieldNames() as $fieldName) {
			$this->ensureField($branch, $fieldName);
		}
	}

	/**
	 * Allocate a loader expression without adding it to any record.
	 */
	public function allocateColumn(SelectQuery $query, ValueExpressionInterface $expression): string
	{
		$alias = 'c' . $this->nextAlias++;
		$queryId = spl_object_id($query);
		$this->queries[$queryId] = $query;
		$this->expressionsByQuery[$queryId][$alias] = $expression;

		return $alias;
	}

	/**
	 * Write all allocated columns (`c0`, `c1`, ...) as explicit selections onto
	 * their respective execution queries.
	 */
	public function applyToQueries(): void
	{
		foreach ($this->queries as $queryId => $query) {
			$expressions = $this->expressionsByQuery[$queryId] ?? [];

			$query->getSelections()->clear();
			if ($expressions === []) {
				continue;
			}

			$selects = [];

			foreach ($expressions as $alias => $expression) {
				$selects[] = $expression->as($alias);
			}

			$query->getSelections()->addAll($selects);
		}
	}

	/**
	 * Read a planned scalar. An absent optional child projects null, while an
	 * omitted executor column supplies no value, even for a nullable field.
	 * @param array<int|string, Record|array<string, mixed>> $sources Occurrence-specific fields.
	 */
	public function readValue(LoadBranch $branch, Record $record, array $sources, RepresentationNodeInterface $node, mixed &$value): bool
	{
		if ($node instanceof FieldNode && isset($sources[$node->getSourcePathKey()])) {
			return self::readField($sources[$node->getSourcePathKey()], $node->getFieldName(), $value);
		}

		$alias = $this->getColumns($branch)->getProjectionAlias($node->getPath());
		if ($alias !== null) {
			return $branch->readProjection($record, $alias, $value);
		}

		return $node instanceof FieldNode && $node->getSelectionPath() !== null
			&& self::readPath($branch, $record, $node->getSelectionPath(), $node->getFieldName(), $value);
	}

	/**
	 * Read a private bound logical input for a {@see ComputedNode}, distinguishing
	 * absent columns from explicit nulls and preventing record-reuse leakage on sparse rows.
	 *
	 * @param array<int|string, Record|array<string, mixed>> $sources
	 * @param array<string, mixed>|null $rowFields
	 */
	public function readInput(
		LoadBranch $branch,
		Record $record,
		array $sources,
		?array $rowFields,
		string $representedKey,
		FieldNode $input,
		mixed &$value,
	): bool {
		$sourceKey = $input->getSourcePathKey();
		$fieldName = $input->getFieldName();

		if ($rowFields !== null && $sourceKey === $representedKey) {
			return self::readField($rowFields, $fieldName, $value);
		}

		$alias = $this->getColumns($branch)->getPrivateAlias($sourceKey, $fieldName);
		if ($alias !== null) {
			return $branch->readProjection($record, $alias, $value);
		}
		if (isset($sources[$sourceKey])) {
			return self::readField($sources[$sourceKey], $fieldName, $value);
		}

		$path = $input->getSelectionPath();

		return $path !== null && $path !== [] && self::readPath($branch, $record, $path, $fieldName, $value);
	}

	/** @param Record|array<string, mixed> $source */
	private static function readField(Record|array $source, string $field, mixed &$value): bool
	{
		$fields = $source instanceof Record ? $source->getFields() : $source;
		if (! array_key_exists($field, $fields)) {
			return false;
		}
		$value = $fields[$field];

		return true;
	}

	/** @param list<string> $path */
	private static function readPath(LoadBranch $branch, Record $record, array $path, string $field, mixed &$value): bool
	{
		// Only to-one paths are delegated to loaded children during planning.
		foreach ($path as $segment) {
			$branch = $branch->getChild($segment);
			$record = $branch->getMembers($record);
			if ($record === null) {
				$value = null;

				return true;
			}
			if (is_array($record) && isset($record['target'])) {
				$record = $record['target'];
			} elseif (is_array($record)) {
				return false;
			}
		}

		return self::readField($record, $field, $value);
	}

	/**
	 * Allocated SQL aliases and expressions for a query.
	 *
	 * @return array<string, ValueExpressionInterface>
	 */
	public function getExpressionsForQuery(SelectQuery $query): array
	{
		return $this->expressionsByQuery[spl_object_id($query)] ?? [];
	}

	private function planField(LoadBranch $branch, FieldNode $field, bool $private = false): void
	{
		$path = $field->getPath();
		$fieldName = $field->getFieldName();
		$sourcePath = $field->getSelectionPath();
		if ($sourcePath === null) {
			if ($branch instanceof RelationLoadBranch) {
				for ($part = $branch->getFirst(); $part !== $branch; $part = $part->getNext()) {
					if ($part->getSourceKey() === $field->getSourcePathKey()) {
						$part->requireFields([$fieldName]);

						return;
					}
				}
			}

			throw new RelationLoaderException("Missing structural source for '{$path}'.");
		}

		if ($sourcePath !== []) {
			$child = $this->loadedToOneChild($branch, $sourcePath);

			if ($child instanceof RelationLoadBranch) {
				$child->requireFields([$fieldName]);

				return;
			}

			if (! $this->isMapped($branch)) {
				throw new RelationLoaderException("Flat field '{$path}' requires a loaded to-one relation or a query source.");
			}
			$key = $field->getSourcePathKey();
			$this->sources[spl_object_id($branch)][$key] ??= $this->resolveFlatSource($branch, $sourcePath);
			$alias = $this->ensureField($branch, $fieldName, $key);
			if ($private) {
				$this->getColumns($branch)->projectPrivate($key, $fieldName, $alias);
			} else {
				$this->getColumns($branch)->project($path, $alias);
			}

			return;
		}

		if ($this->isMapped($branch)) {
			$this->ensureField($branch, $fieldName);
		} else {
			$branch->requireFields([$fieldName]);
		}
	}

	/**
	 * Preserve the paired keys of flat to-one joins that have no separate loader.
	 */
	public function planFlatKeys(LoadBranch $branch): void
	{
		$schema = $branch->getRepresentationSchema();
		$id = spl_object_id($branch);
		$keys = [];
		foreach ($schema->getSources() as $source) {
			$path = $source->getSelectionPath();
			if (! $path || ! isset($this->sources[$id][$source->getPathKey()])) {
				continue;
			}
			$prefix = $schema->getRepresentedPath();
			$links = array_slice($source->getSourceLinks(), count($prefix));
			foreach ($links as $i => $step) {
				$linksAtStep = $step->getRelationPath()->navigationPath();
				if (count($linksAtStep) !== 1 || $linksAtStep[0]->cardinality->isMany()) {
					break;
				}
				$link = $linksAtStep[0];
				$this->bindFlatKeys($branch, $keys, $prefix, $link->source, $link->keys->getLeftFields());
				$prefix[] = $path[$i];
				$key = FieldNode::sourcePathKey($prefix);
				$this->sources[$id][$key] ??= $this->resolveFlatSource($branch, array_slice($path, 0, $i + 1));
				$this->bindFlatKeys($branch, $keys, $prefix, $link->target, $link->keys->getRightFields());
			}
		}

		if ($keys !== []) {
			$this->flatKeys[$id] = $keys;
		}
	}

	public function hasFlatKeys(LoadBranch $branch): bool
	{
		return isset($this->flatKeys[spl_object_id($branch)]);
	}

	public function ingestFlatKeys(LoadBranch $branch, array $sqlRow): void
	{
		foreach ($this->flatKeys[spl_object_id($branch)] ?? [] as [$collection, $columns]) {
			$row = [];
			foreach ($columns as $name => $alias) {
				if (! array_key_exists($alias, $sqlRow)) {
					continue 2;
				}
				$row[$name] = $sqlRow[$alias];
			}
			if (LoadBranch::extractKeyTuple($collection->getPrimaryKey(), $row) !== null) {
				$branch->ingest($collection, $row);
			}
		}
	}

	/**
	 * @param array<string, array{CollectionInterface, array<string, string>}> $keys
	 * @param list<string> $path
	 * @param list<string> $fields
	 */
	private function bindFlatKeys(LoadBranch $branch, array &$keys, array $path, CollectionInterface $collection, array $fields): void
	{
		if (! $collection->hasPrimaryKey()) {
			return;
		}
		$pk = $collection->getPrimaryKey();
		// Selected sources already supply their primary keys.
		if (array_diff($fields, $pk) === [] && $branch->getRepresentationSchema()->getSource($path) !== null) {
			return;
		}
		$key = FieldNode::sourcePathKey($path);
		$keys[$key] ??= [$collection, []];
		foreach ([...$pk, ...$fields] as $name) {
			$keys[$key][1][$name] = $this->ensureField($branch, $name, $key);
		}
	}

	private function planExpression(LoadBranch $branch, ExpressionNode $expressionSchema): ?string
	{
		$expression = $expressionSchema->getExpression();

		if ($expression instanceof AliasedExpression) {
			$expression = $expression->getExpression();
		}

		if (! $expression instanceof ValueExpressionInterface) {
			return null;
		}

		if ($branch instanceof RelationLoadBranch && AggregateExpression::containsAggregateAtCurrentLevel($expression)) {
			throw UnsupportedQueryException::forReason('A grouped aggregate cannot supply a per-item value.');
		}

		$origin = $expressionSchema->getOriginSource();
		$map = $this->getSourceMap($branch, $origin instanceof QuerySourceInterface ? $origin : null);

		return $this->allocateColumn($this->getAnchor($branch)->getQuery(), $expression->rebind($map));
	}

	private function ensureField(LoadBranch $branch, string $fieldName, ?string $sourceKey = null): string
	{
		$query = $this->getAnchor($branch)->getQuery();
		$represented = $branch instanceof RelationLoadBranch ? $branch->getSourceKey() : $branch->getRepresentationSchema()->getRepresentedSourceKey();
		if ($sourceKey === null || $sourceKey === $represented) {
			$columns = $this->getColumns($branch);

			return $columns->getFields()[$fieldName] ?? $columns->bindField(
				$fieldName,
				$this->allocateColumn($query, $this->getSource($branch)->field($fieldName)),
			);
		}
		$id = spl_object_id($branch);
		$source = $this->sources[$id][$sourceKey] ?? throw new RelationLoaderException("Missing intermediate source '{$sourceKey}'.");

		return $this->flatColumns[$id][$sourceKey][$fieldName] ??= $this->allocateColumn($query, $source->field($fieldName));
	}

	/**
	 * @param list<string> $sourcePath
	 */
	private function resolveFlatSource(LoadBranch $branch, array $sourcePath): QuerySourceInterface
	{
		$projection = $branch->getProjectionLevel();
		$source = $projection;

		foreach ($sourcePath as $segment) {
			$source = $source->findRelationRef($segment) ?? $source->relation($segment);
		}

		$target = $this->getAnchor($branch);
		$source = SourceMap::of($projection, $target)->remap($source);
		if ($source instanceof RelationRef && ($source->hasJoinedSource() || $target instanceof RelationRef)) {
			return $source->getJoinedSource();
		}

		return $source;
	}

	/**
	 * Loaded to-one child destination matching a relative source path, or null.
	 *
	 * @param list<string> $relativePath
	 */
	private function loadedToOneChild(LoadBranch $parent, array $relativePath): ?RelationLoadBranch
	{
		if ($relativePath === []) {
			return null;
		}

		$current = $parent;

		foreach ($relativePath as $segment) {
			$next = null;

			foreach ($current->getChildren() as $child) {
				if (
					$child->getSelection()->getName() === $segment
					&& $child->getSelection()->isSelected()
				) {
					$next = $child->getResult();

					break;
				}
			}

			if (! $next instanceof RelationLoadBranch || $next->returnsMany()) {
				return null;
			}

			$current = $next;
		}

		return $current instanceof RelationLoadBranch ? $current : null;
	}
}
