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
use ON\Data\Schema\RepresentationNode;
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

	/** @internal */
	public function columnsFor(LoadBranch $branch): FetchColumns
	{
		return $this->columns[spl_object_id($branch)] ??= new FetchColumns();
	}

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
	public function itemExpressions(Load $branch, array $row): array
	{
		$plan = $this->itemExpressions[spl_object_id($branch)] ?? null;

		return $plan?->expand($row) ?? [];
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

	/** @var array<int, array<string, array<string, string>>> Flat join columns by branch, source and field. */
	private array $flatColumns = [];

	public function planBranch(
		LoadBranch $branch,
		RepresentationSchema $schema,
		bool $includeIdentity = true,
	): void {
		$branch->setRepresentationSchema($schema);
		$branch->setFetchMapping($this);

		$itemPaths = [];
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
				$alias = $this->planExpression($branch, $node);
				if ($alias === null) {
					continue;
				}
				if ($schema->getRepresentedPath() !== [] && $schema->getSource([]) !== null) {
					$itemPaths[$alias] = [$node->getPath()];
				} else {
					$this->columnsFor($branch)->project($node->getPath(), $alias);
				}
			}
		}
		if ($itemPaths !== []) {
			$this->itemExpressions[spl_object_id($branch)] = new CompiledArrayPaths($itemPaths);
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
	 * Read a planned scalar. An absent optional child projects null, while an
	 * omitted executor column supplies no value, even for a nullable field.
	 * @param array<int|string, Record|array<string, mixed>> $sources Occurrence-specific fields.
	 */
	public function readValue(LoadBranch $branch, Record $record, array $sources, RepresentationNode $node, mixed &$value): bool
	{
		if ($node instanceof FieldNode && isset($sources[$node->getSourcePathKey()])) {
			$source = $sources[$node->getSourcePathKey()];
			$key = $node->getFieldName();
			if ($source instanceof Record) {
				return $branch->read->read($source, $key, $value);
			}
			if (! array_key_exists($key, $source)) {
				return false;
			}
			$value = $source[$key];

			return true;
		}

		$alias = $this->columnsFor($branch)->projectionAlias($node->getPath());
		if ($alias !== null) {
			return $branch->readProjection($record, $alias, $value);
		}
		if (! $node instanceof FieldNode || $node->getSelectionPath() === null) {
			return false;
		}
		// Only to-one paths are delegated to loaded children during planning.
		foreach ($node->getSelectionPath() as $segment) {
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

		return $branch->readField($record, $node->getFieldName(), $value);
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

				return;
			}

			if (! $this->isMapped($branch)) {
				throw new RelationLoaderException("Flat field '{$path}' requires a loaded to-one relation or a query source.");
			}
			$key = $field->getSourcePathKey();
			$this->sources[spl_object_id($branch)][$key] ??= $this->resolveFlatSource($branch, $sourcePath);
			$this->columnsFor($branch)->project($path, $this->ensureField($branch, $fieldName, $key));

			return;
		}

		if ($this->isMapped($branch)) {
			$this->ensureField($branch, $fieldName);
		} else {
			$branch->requireFields([$fieldName]);
		}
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

	private function planExpression(LoadBranch $branch, ExpressionNode $expressionSchema): ?string
	{
		$expression = $expressionSchema->getExpression();

		if ($expression instanceof AliasedExpression) {
			$expression = $expression->getExpression();
		}

		if (! $expression instanceof ValueExpressionInterface) {
			return null;
		}

		if ($branch instanceof Load && AggregateExpression::containsAggregateAtCurrentLevel($expression)) {
			throw UnsupportedQueryException::forReason('A grouped aggregate cannot supply a per-item value.');
		}

		$origin = $expressionSchema->getOriginSource();
		$map = $this->sourceMap($branch, $origin instanceof QuerySourceInterface ? $origin : null);

		return $this->allocateColumn($this->anchor($branch)->getQuery(), $expression->rebind($map));
	}

	private function ensureField(LoadBranch $branch, string $fieldName, ?string $sourceKey = null): string
	{
		$query = $this->anchor($branch)->getQuery();
		$represented = $branch instanceof Load ? $branch->sourceKey : $branch->getRepresentationSchema()->getRepresentedSourceKey();
		if ($sourceKey === null || $sourceKey === $represented) {
			$columns = $this->columnsFor($branch);

			return $columns->fields()[$fieldName] ?? $columns->bindField(
				$fieldName,
				$this->allocateColumn($query, $this->source($branch)->field($fieldName)),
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
}
