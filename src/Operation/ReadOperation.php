<?php

declare(strict_types=1);

namespace ON\Data\Operation;

use Closure;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Key;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Join;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\Selection\SelectionItem;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\SourceMap;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\ObjectSelection;
use UnitEnum;

/** @internal Gather references from the execution copy before ORM identity fields are added. */
final class ReadOperation
{
	/** @var array<int, array<string, true>> */
	private array $fields = [];
	/** @var array<int, array<int, array{CollectionInterface, array<string, true>}>> */
	private array $exposures = [];
	/** @var array<int, OperationContext> */
	private array $inspected = [];
	/** @var list<SelectQuery> */
	private array $queries = [];
	/** @var array<int, CollectionInterface> */
	private array $collections = [];

	public function __construct(private readonly Execution $execution)
	{
	}

	public function field(QuerySourceInterface $source, string $name, ?RelationInterface $exposed = null): void
	{
		$id = spl_object_id($source);
		if ($exposed === null) {
			$this->fields[$id][$name] = true;

			return;
		}

		$owner = $exposed->getRelationPath()->resolveStep(0)->target;
		$key = spl_object_id($owner);
		$this->exposures[$id][$key] ??= [$owner, []];
		$this->exposures[$id][$key][1] += array_fill_keys($owner->getFieldAliases()[$name] ?? [$name], true);
	}

	public function query(SelectQuery $query): void
	{
		$this->queries[] = $query;
	}

	public function run(SelectQuery $query, Action $action, ?Key $key, ?UnitEnum $permission, Closure $fetch): mixed
	{
		$root = $query;
		while ($root->isDerivedSource()) {
			$root = $root->getFrom()->getInnerQuery();
		}
		$collection = $root->getCollection();
		$e = $this->execution;
		if ($permission !== null && $e->behaviors->operationFor($collection, $permission) !== $action) {
			throw AccessDeniedException::forUser($e->user);
		}
		$context = $this->inspect($root, $action, $key, $permission);
		foreach ($this->queries as $part) {
			if ($part !== $root && ! $part->isDerivedSource()) {
				$relation = $part->getCorrelation();
				$covered = $relation === null ? null : ($this->inspected[spl_object_id($relation)] ?? null);
				$this->inspect($part, $covered?->operation ?? Action::List, parent: $covered?->parent);
			}
			foreach ($part->getJoins() as $join) {
				$this->inspect($join, Action::List);
			}
		}

		return $e->behaviors->run($context, function () use ($e, $context, $query, $fetch) {
			$scopes = $e->planner->plan($query->getScopeContext(), $this->collections, $e->user, $context, $e->authorize);

			return $fetch($scopes, $this->queries);
		});
	}

	private function inspect(
		SelectQuery|RelationRef|Join $source,
		Action $action,
		?Key $key = null,
		?UnitEnum $permission = null,
		?OperationContext $parent = null,
		?string $relationName = null,
	): OperationContext {
		$collection = $source->getCollection();
		$this->collections[spl_object_id($collection)] = $collection;
		$names = $this->fields[spl_object_id($source)] ?? [];
		$origins = $this->exposures[spl_object_id($source)] ?? [];
		if (! $source instanceof Join) {
			$resolved = $source->getSelections()->resolvedProjection();
			foreach ($source->getSelections() as $selection) {
				$node = $selection->getExpression();
				if ($node instanceof ObjectSelection) {
					$node = $resolved?->getBindings()[$node->getPath()]
						?? $node->bind($collection, $source instanceof RelationRef ? $source->getDefinition() : null, $node->getPath());
				}
				$leaves = $node instanceof ObjectNode ? $node->descendants() : [$node];
				foreach ($leaves as $leaf) {
					if ($leaf instanceof ComputedNode) {
						foreach ($leaf->inputs() as $field) {
							foreach ($collection->getFieldAliases()[$field] ?? [$field] as $alias) {
								$names[$alias] = true;
							}
						}

						continue;
					}
					if (! $leaf instanceof FieldNode) {
						continue;
					}
					$field = $leaf;
					$owner = $field->getCollection();
					$name = $field->getFieldName();
					$aliases = $owner->getFieldAliases()[$name] ?? [$name];
					$selection = $field->getSelectionPath();
					if ($selection === []) {
						$names += array_fill_keys($aliases, true);
					} elseif ($selection === null) {
						$path = spl_object_id($owner);
						$origins[$path] ??= [$owner, []];
						$origins[$path][1] += array_fill_keys($aliases, true);
					} else {
						$related = $source;
						foreach ($selection as $segment) {
							$related = $related->findRelationRef($segment) ?? $related->relation($segment);
						}
						foreach ($aliases as $alias) {
							$this->field($related, $alias);
						}
					}
				}
			}
		}
		$children = $source instanceof Join ? [] : $source->getRelationRefs();
		foreach ($children as $child) {
			$names[$child->getDefinition()->getName()] = true;
		}
		if ($source instanceof RelationRef) {
			$relationName = $source->getDefinition()->getName();
		} elseif ($source instanceof SelectQuery) {
			$relationName ??= $source->getCorrelation()?->getDefinition()->getName();
		}
		$context = new OperationContext(
			$collection,
			$action,
			$this->execution->user,
			$key,
			fields: array_keys($names),
			parent: $parent,
			relation: $relationName,
			permission: $permission,
		);
		$this->execution->authorize($context);
		foreach ($origins as [$owner, $fields]) {
			$this->collections[spl_object_id($owner)] = $owner;
			$this->execution->authorize(new OperationContext(
				$owner,
				$action,
				$this->execution->user,
				fields: array_keys($fields),
				parent: $parent,
				relation: $context->relation,
			));
		}
		$this->inspected[spl_object_id($source)] = $context;
		if ($this->execution->authorize && ! $source instanceof Join && (! $source instanceof RelationRef || $source->hasSelectedSubtree())) {
			$this->restrictSelection($source, $context);
		}
		foreach ($children as $child) {
			$relation = $child->getDefinition();
			foreach ($child->getRelationPath()->membershipCollections() as $member) {
				$this->collections[spl_object_id($member)] = $member;
			}
			$childAction = $relation->getCardinality()->isMany() ? Action::List : Action::Get;
			if ($child->getRelationPath()->destination !== null) {
				$this->inspect($child, $childAction, parent: $context);

				continue;
			}

			$execution = $this->execution;
			$child->deferTargetAccess(static function (SelectQuery $target) use ($execution, $context, $relation, $childAction): array {
				$access = new self($execution);
				$query = $target->rebind(SourceMap::inspecting($access->field(...), $access->query(...)));
				$access->inspect($query, $childAction, parent: $context, relationName: $relation->getName());
				$scopes = $query->getScopeContext();
				foreach ($access->collections as $collection) {
					$scopes = $execution->planner->planNested($scopes, $collection, $context, $execution->authorize);
				}

				return [$query, $scopes];
			});
		}

		return $context;
	}

	private function restrictSelection(SelectQuery|RelationRef $source, OperationContext $context): void
	{
		$selections = $source->getSelections();
		foreach ($selections->getAll() as $item) {
			$expr = $item->getExpression();
			if (! $expr instanceof StarExpression) {
				continue;
			}
			if ($expr->getSource() !== $source) {
				throw AccessDeniedException::forUser($context->user);
			}
			$selections->removeWhere(static fn (SelectionItem $candidate) => $candidate === $item);
			$readable = $this->execution->policies->readableFields($context);
			foreach (array_intersect($context->collection->getVisibleFields(), $readable) as $name) {
				$field = $source->field($name);
				$selections->add($source instanceof RelationRef ? $field->as($name) : $field);
			}
		}
	}
}
