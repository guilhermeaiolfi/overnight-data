<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\Exception\LoadRuntimeException;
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
use ON\Data\Schema\RepresentationNode;
use ON\Data\Schema\RepresentationSchema;

/**
 * Bidirectional mapping between the schema/branch abstraction and flat SQL
 * result columns (`c0`, `c1`, `c2`, ...) for one fetch execution.
 *
 * Forward: plans schema scalar paths and loader-required fields onto execution
 * queries with collision-free aliases.
 * Reverse: extracts branch-local record values from SQL rows and resolves
 * schema paths (including flat fields delegated to a loaded to-one child).
 */
final class FetchMapping
{
	/** @var array<int, SelectQuery|RelationRef> Statement root or joined relation for each mapped level. */
	private array $bindings = [];

	/** @internal */
	public function bind(Load $load, QuerySourceInterface $source): void
	{
		$query = $source->getQuery();
		$actual = $source instanceof RelationRef ? $source->getJoinedSource() : $source;
		if ($load->getFetchMapping() !== $this || $this->isMapped($load)
			|| $actual->getQuery() !== $query || $actual->getCollection() !== $load->getCollection()) {
			throw new RelationLoaderException("Invalid or duplicate query source for {$load->label()}.");
		}

		if (! $source instanceof SelectQuery && ! $source instanceof RelationRef) {
			$source = new RelationRef($query, $load->getRelation(), alias: $load === $load->first ? $load->selection->getAlias() : null);
			$source->setJoinedSource($actual);
		}
		$this->bindings[spl_object_id($load)] = $source;
	}

	public function isMapped(LoadBranch $level): bool
	{
		return $level instanceof RootLoadBranch || isset($this->bindings[spl_object_id($level)]);
	}

	public function anchor(LoadBranch $level): SelectQuery|RelationRef
	{
		return $level instanceof RootLoadBranch ? $level->getProjectionLevel()
			: $this->bindings[spl_object_id($level)] ?? throw new RelationLoaderException("No SQL source for {$level->label()}.");
	}

	public function source(LoadBranch $level): QuerySourceInterface
	{
		$anchor = $this->anchor($level);

		return $anchor instanceof RelationRef ? $anchor->getJoinedSource() : $anchor;
	}

	/** @var array<int, array<string, true>> */
	private array $projectionKeys = [];

	/** @return array{array, array} Logical fields and projection-only values. */
	public function splitRow(LoadBranch $branch, array $sqlRow): array
	{
		$values = [];
		foreach ($this->columnsFor($branch) as $field => $alias) {
			if (! array_key_exists($alias, $sqlRow)) {
				throw LoadRuntimeException::missingRecordField($field);
			}
			$values[$field] = $sqlRow[$alias];
		}

		return $this->splitValues($branch, $values);
	}

	/** Separate only the columns actually supplied by a flat result. */
	public function splitValues(LoadBranch $branch, array $values): array
	{
		$extras = $this->projectionKeys[spl_object_id($branch)] ?? null;
		if ($extras === null) {
			return [$values, []];
		}

		return [array_diff_key($values, $extras), array_intersect_key($values, $extras)];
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

	/** @var array<int, array<string, string>> Per-item expression path => SQL alias. */
	private array $itemExpressions = [];

	/** @return array<string, mixed> */
	public function itemExpressions(Load $branch, array $row): array
	{
		$values = [];
		foreach ($this->itemExpressions[spl_object_id($branch)] ?? [] as $path => $alias) {
			if (array_key_exists($alias, $row)) {
				$values[$path] = $row[$alias];
			}
		}

		return $values;
	}

	public function sourceMap(LoadBranch $branch, ?QuerySourceInterface $origin = null): SourceMap
	{
		$level = $branch->getProjectionLevel();
		$target = $this->anchor($branch);
		$map = SourceMap::of($level, $target);
		if ($origin !== null && $origin !== $level) {
			$map = $map->with($origin, $target);
		}
		if (! $branch instanceof Load) {
			return $map;
		}
		for ($part = $branch->first; $part !== $branch; $part = $part->next) {
			if (! $this->isMapped($part) || $this->anchor($part)->getQuery() !== $this->anchor($branch)->getQuery()) {
				continue;
			}
			$role = $part->getRelation();
			$source = $this->source($part);
			$map = $map->withIntermediate($level, $role, $source);
			if ($origin !== null && $origin !== $level) {
				$map = $map->withIntermediate($origin, $role, $source);
			}
		}

		return $map;
	}

	/** @var array<int, array<string, array<string, string>>> Branch, source path, logical key → SQL alias. */
	private array $columnsByBranch = [];

	/**
	 * Schema path lookup: [branchId][schemaPath] => {valueKey, childPath}.
	 *
	 * @var array<int, array<string, array{valueKey: string, childPath: ?list<string>}>>
	 */
	private array $pathBindings = [];

	public function planBranch(
		LoadBranch $branch,
		RepresentationSchema $schema,
		bool $includeIdentity = true,
	): void {
		$branch->setRepresentationSchema($schema);
		$branch->setFetchMapping($this);

		foreach ($schema->getBindings() as $node) {
			if ($node instanceof ComputedNode) {
				$branch->requireFields($node->inputs());

				continue;
			}

			if ($node instanceof FieldNode) {
				if (! $includeIdentity && $node->isImplicit()) {
					continue;
				}

				$this->planField($branch, $node);

				continue;
			}

			if ($node instanceof ExpressionNode) {
				if (! $this->isMapped($branch)) {
					throw new RelationLoaderException("Expression '{$node->getPath()}' requires a query source.");
				}
				$this->planExpression($branch, $node);
			}
		}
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
		$alias = $this->nextSqlAlias();
		$this->recordExpression($query, $alias, $expression);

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

			if ($expressions === []) {
				continue;
			}

			$query->getSelections()->clear();
			$selects = [];

			foreach ($expressions as $alias => $expression) {
				$selects[] = $expression->as($alias);
			}

			$query->getSelections()->addAll($selects);
		}
	}

	/**
	 * Branch column map: valueKey => sqlAlias (`c0`, `c1`, ...).
	 *
	 * @return array<string, string>
	 */
	public function columnsFor(LoadBranch $branch): array
	{
		$sourceKey = $branch instanceof Load ? $branch->sourceKey : $branch->getRepresentationSchema()->getRepresentedSourceKey();

		return $this->columnsByBranch[spl_object_id($branch)][$sourceKey] ?? [];
	}

	/**
	 * Extract branch-local values from one SQL result row.
	 *
	 * @param array<string, mixed> $sqlRow
	 * @return array<string, mixed>
	 */
	public function extractRow(LoadBranch $branch, array $sqlRow): array
	{
		$values = [];

		foreach ($this->columnsFor($branch) as $valueKey => $sqlAlias) {
			if (array_key_exists($sqlAlias, $sqlRow)) {
				$values[$valueKey] = $sqlRow[$sqlAlias];
			}
		}

		return $values;
	}

	/**
	 * Read a planned scalar. An absent optional child projects null, while an
	 * omitted executor column supplies no value, even for a nullable field.
	 * @param array<int|string, Record|array<string, mixed>> $sources Occurrence-specific fields.
	 */
	public function readValue(LoadBranch $branch, Record $record, array $sources, RepresentationNode $node, mixed &$value): bool
	{
		if ($node instanceof FieldNode && isset($sources[$node->getSourcePathKey()])) {
			$source = $sources[$node->getSourcePathKey()];
			$fields = $source instanceof Record ? $branch->read->fields($source) : $source;
			$key = $node->getFieldName();
		} else {
			$path = $node->getPath();
			$binding = $this->pathBindings[spl_object_id($branch)][$path] ?? null;
			if ($binding === null) {
				return false;
			}
			// Only to-one paths are delegated to loaded children during planning.
			foreach ($binding['childPath'] ?? [] as $segment) {
				$branch = $branch->child($segment);
				$record = $branch->members($record);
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
			$fields = $branch->values($record);
			$key = $binding['valueKey'];
		}

		if (! array_key_exists($key, $fields)) {
			return false;
		}
		$value = $fields[$key];

		return true;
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

	private function planField(LoadBranch $branch, FieldNode $field): void
	{
		$path = $field->getPath();
		$fieldName = $field->getFieldName();
		$sourcePath = $field->getSelectionPath();
		if ($sourcePath === null) {
			if ($branch instanceof Load) {
				for ($part = $branch->first; $part !== $branch; $part = $part->next) {
					if ($part->sourceKey === $field->getSourcePathKey()) {
						$part->requireFields([$fieldName]);

						return;
					}
				}
			}

			throw new RelationLoaderException("Missing structural source for '{$path}'.");
		}

		if ($sourcePath !== []) {
			$child = $this->loadedToOneChild($branch, $sourcePath);

			if ($child instanceof Load) {
				$child->requireFields([$fieldName]);
				$this->pathBindings[spl_object_id($branch)][$path] = [
					'valueKey' => $fieldName,
					'childPath' => array_values($sourcePath),
				];

				return;
			}

			if (! $this->isMapped($branch)) {
				throw new RelationLoaderException("Flat field '{$path}' requires a loaded to-one relation or a query source.");
			}
			$key = $field->getSourcePathKey();
			$this->sources[spl_object_id($branch)][$key] ??= $this->resolveFlatSource($branch, $sourcePath);
			$this->bindProjectedColumn($branch, $path, $this->ensureField($branch, $fieldName, $key));

			return;
		}

		if ($this->isMapped($branch)) {
			$this->ensureField($branch, $fieldName);
		} else {
			$branch->requireFields([$fieldName]);
		}
		$this->pathBindings[spl_object_id($branch)][$path] = [
			'valueKey' => $fieldName,
			'childPath' => null,
		];
	}

	/**
	 * Preserve the paired keys of flat to-one joins that have no loader observing them.
	 * @return array<string, array{CollectionInterface, array<string, string>}> Source to logical field aliases.
	 */
	public function planFlatKeys(LoadBranch $branch): array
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
				$this->bindObservedKeys($branch, $keys, $prefix, $link->source, $link->keys->getLeftFields());
				$prefix[] = $path[$i];
				$key = FieldNode::sourcePathKey($prefix);
				$this->sources[$id][$key] ??= $this->resolveFlatSource($branch, array_slice($path, 0, $i + 1));
				$this->bindObservedKeys($branch, $keys, $prefix, $link->target, $link->keys->getRightFields());
			}
		}

		return $keys;
	}

	/**
	 * @param array<string, array{CollectionInterface, array<string, string>}> $keys
	 * @param list<string> $path
	 * @param list<string> $fields
	 */
	private function bindObservedKeys(LoadBranch $branch, array &$keys, array $path, CollectionInterface $collection, array $fields): void
	{
		if (! $collection->hasPrimaryKey()) {
			return;
		}
		$pk = $collection->getPrimaryKey();
		// Materialized sources already publish their identities through their fetched rows.
		if (array_diff($fields, $pk) === [] && $branch->getRepresentationSchema()->getSource($path) !== null) {
			return;
		}
		$key = FieldNode::sourcePathKey($path);
		$keys[$key] ??= [$collection, []];
		foreach ([...$pk, ...$fields] as $name) {
			$keys[$key][1][$name] = $this->ensureField($branch, $name, $key);
		}
	}

	private function planExpression(LoadBranch $branch, ExpressionNode $expressionSchema): void
	{
		$path = $expressionSchema->getPath();
		$expression = $expressionSchema->getExpression();

		if ($expression instanceof AliasedExpression) {
			$expression = $expression->getExpression();
		}

		if (! $expression instanceof ValueExpressionInterface) {
			return;
		}

		if ($branch instanceof Load && AggregateExpression::containsAggregateAtCurrentLevel($expression)) {
			throw UnsupportedQueryException::forReason('A grouped aggregate cannot supply a per-item value.');
		}

		$origin = $expressionSchema->getOriginSource();
		$map = $this->sourceMap($branch, $origin instanceof QuerySourceInterface ? $origin : null);

		$alias = $this->allocateColumn($this->anchor($branch)->getQuery(), $expression->rebind($map));
		// An expression can vary between two items that share a destination.
		$schema = $branch->getRepresentationSchema();
		if ($schema->getRepresentedPath() !== [] && $schema->getSource([]) !== null) {
			$this->itemExpressions[spl_object_id($branch)][$path] = $alias;

			return;
		}
		$this->bindProjectedColumn($branch, $path, $alias);
	}

	/** Flat joins and expressions share the row with logical fields. No prefix is reserved. */
	private function bindProjectedColumn(LoadBranch $branch, string $path, string $alias): void
	{
		$valueKey = $alias;
		while ($branch->getCollection()->hasField($valueKey)) {
			$valueKey = $this->nextSqlAlias();
		}
		$this->projectionKeys[spl_object_id($branch)][$valueKey] = true;
		$this->columnsByBranch[spl_object_id($branch)][$branch->getRepresentationSchema()->getRepresentedSourceKey()][$valueKey] = $alias;
		$this->pathBindings[spl_object_id($branch)][$path] = [
			'valueKey' => $valueKey,
			'childPath' => null,
		];
	}

	private function ensureField(LoadBranch $branch, string $fieldName, ?string $sourceKey = null): string
	{
		$id = spl_object_id($branch);
		$represented = $branch instanceof Load ? $branch->sourceKey : $branch->getRepresentationSchema()->getRepresentedSourceKey();
		$sourceKey ??= $represented;
		if (isset($this->columnsByBranch[$id][$sourceKey][$fieldName])) {
			return $this->columnsByBranch[$id][$sourceKey][$fieldName];
		}
		$source = $sourceKey === $represented ? $this->source($branch)
			: $this->sources[$id][$sourceKey] ?? throw new RelationLoaderException("Missing intermediate source '{$sourceKey}'.");

		return $this->columnsByBranch[$id][$sourceKey][$fieldName] = $this->allocateColumn($this->anchor($branch)->getQuery(), $source->field($fieldName));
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

		$target = $this->anchor($branch);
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
	private function loadedToOneChild(LoadBranch $parent, array $relativePath): ?Load
	{
		if ($relativePath === []) {
			return null;
		}

		$current = $parent;

		foreach ($relativePath as $segment) {
			$next = null;

			foreach ($current->getChildren() as $child) {
				if (
					$child->selection->getName() === $segment
					&& $child->selection->isSelected()
				) {
					$next = $child->result;

					break;
				}
			}

			if (! $next instanceof Load || $next->returnsMany()) {
				return null;
			}

			$current = $next;
		}

		return $current instanceof Load ? $current : null;
	}

	private function recordExpression(SelectQuery $query, string $sqlAlias, ValueExpressionInterface $expression): void
	{
		$queryId = spl_object_id($query);
		$this->queries[$queryId] = $query;
		$this->expressionsByQuery[$queryId][$sqlAlias] = $expression;
	}

	private function nextSqlAlias(): string
	{
		return 'c' . $this->nextAlias++;
	}
}
