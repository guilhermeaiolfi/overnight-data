<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Expression\AggregateExpression;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\SourceMap;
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
	/** @var array<int, array<string, true>> */
	private array $projectionKeys = [];

	public function projectionKeys(LoadBranch $branch): array
	{
		return $this->projectionKeys[spl_object_id($branch)] ?? [];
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
	public function itemExpressions(RelationLoadBranch $branch, array $row): array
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
		$target = $branch->getQueryLocalRelation() ?? $branch->getSource();
		$map = SourceMap::of($level, $target);
		if ($origin !== null && $origin !== $level) {
			$map = $map->with($origin, $target);
		}
		if (! $level instanceof RelationRef) {
			return $map;
		}
		$path = $level->getRelationPath();
		foreach ($path->steps as $role) {
			if (! $path->isIntermediate($role)) {
				break;
			}
			$key = FieldNode::sourcePathKey($path->sourcePath($role));
			$source = $this->sources[spl_object_id($branch)][$key] ?? null;
			if ($source === null) {
				continue;
			}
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
				if (! $branch->hasQuery()) {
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
	public function columnsFor(LoadBranch $branch, ?string $sourceKey = null): array
	{
		$sourceKey ??= $branch->getRepresentationSchema()->getRepresentedSourceKey();

		return $this->columnsByBranch[spl_object_id($branch)][$sourceKey] ?? [];
	}

	/**
	 * Extract branch-local values from one SQL result row.
	 *
	 * @param array<string, mixed> $sqlRow
	 * @return array<string, mixed>
	 */
	public function extractRow(LoadBranch $branch, array $sqlRow, ?string $sourceKey = null): array
	{
		$values = [];

		foreach ($this->columnsFor($branch, $sourceKey) as $valueKey => $sqlAlias) {
			if (array_key_exists($sqlAlias, $sqlRow)) {
				$values[$valueKey] = $sqlRow[$sqlAlias];
			}
		}

		return $values;
	}

	/**
	 * Read a planned scalar. An absent optional child projects null, while an
	 * omitted executor column supplies no value, even for a nullable field.
	 * @param array<int|string, array<string, mixed>> $sources Occurrence-specific fields.
	 */
	public function readValue(LoadBranch $branch, ResultRecord $record, array $sources, RepresentationNode $node, mixed &$value): bool
	{
		if ($node instanceof FieldNode && isset($sources[$node->getSourcePathKey()])) {
			$fields = $sources[$node->getSourcePathKey()];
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
				if ($record instanceof ResultOccurrence) {
					$record = $record->target;
				} elseif (is_array($record)) {
					return false;
				}
			}
			$fields = $record->values();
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
			if ($branch->hasQuery()) {
				$this->ensureField($branch, $fieldName, $field->getSourcePathKey());
			}

			return;
		}

		if ($sourcePath !== []) {
			$child = $this->loadedToOneChild($branch, $sourcePath);

			if ($child instanceof RelationLoadBranch) {
				$child->requireFields([$fieldName]);
				$this->pathBindings[spl_object_id($branch)][$path] = [
					'valueKey' => $fieldName,
					'childPath' => array_values($sourcePath),
				];

				return;
			}

			if (! $branch->hasQuery()) {
				throw new RelationLoaderException("Flat field '{$path}' requires a loaded to-one relation or a query source.");
			}
			$key = $field->getSourcePathKey();
			$this->sources[spl_object_id($branch)][$key] ??= $this->resolveFlatSource($branch, $sourcePath);
			$this->bindProjectedColumn($branch, $path, $this->ensureField($branch, $fieldName, $key));

			return;
		}

		if ($branch->hasQuery()) {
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

		if ($branch instanceof RelationLoadBranch && AggregateExpression::containsAggregateAtCurrentLevel($expression)) {
			throw UnsupportedQueryException::forReason('A grouped aggregate cannot supply a per-item value.');
		}

		$origin = $expressionSchema->getOriginSource();
		$map = $this->sourceMap($branch, $origin instanceof QuerySourceInterface ? $origin : null);

		$alias = $this->allocateColumn($branch->getQuery(), $expression->rebind($map));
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

	/** @param list<string> $required Logical correlation and observation inputs. */
	public function bindIntermediate(RelationLoadBranch $branch, RelationInterface $role, QuerySourceInterface $source, array $required): string
	{
		$path = $branch->getRelationRef()->getRelationPath();
		$sourceKey = FieldNode::sourcePathKey($path->sourcePath($role));
		$id = spl_object_id($branch);
		if (! $path->isIntermediate($role) || $source->getQuery() !== $branch->getQuery() || isset($this->sources[$id][$sourceKey])) {
			throw new RelationLoaderException("Invalid or duplicate intermediate source for '{$role->getName()}'.");
		}
		$this->sources[$id][$sourceKey] = $source;
		foreach ($required as $field) {
			$this->ensureField($branch, $field, $sourceKey);
		}

		return $sourceKey;
	}

	private function ensureField(LoadBranch $branch, string $fieldName, ?string $sourceKey = null): string
	{
		$id = spl_object_id($branch);
		$represented = $branch->getRepresentationSchema()->getRepresentedSourceKey();
		$sourceKey ??= $represented;
		if (isset($this->columnsByBranch[$id][$sourceKey][$fieldName])) {
			return $this->columnsByBranch[$id][$sourceKey][$fieldName];
		}
		$source = $sourceKey === $represented ? $branch->getSource()
			: $this->sources[$id][$sourceKey] ?? throw new RelationLoaderException("Missing intermediate source '{$sourceKey}'.");

		return $this->columnsByBranch[$id][$sourceKey][$fieldName] = $this->allocateColumn($branch->getQuery(), $source->field($fieldName));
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

		$target = $branch->getQueryLocalRelation() ?? $branch->getQuery();
		$source = SourceMap::of($projection, $target)->remap($source);
		if ($source instanceof RelationRef && $source->hasJoinedSource()) {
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
					$child->getRelationRef()->getName() === $segment
					&& $child->getRelationRef()->isSelected()
				) {
					$next = $child;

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
