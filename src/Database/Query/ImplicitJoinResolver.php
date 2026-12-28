<?php

declare(strict_types=1);

namespace ON\Data\Database\Query;

use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\Condition\ConditionItem;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\SourceMap;
use ON\Data\Schema\RepresentationNodeInterface;

/**
 * Resolves relation references used by the prepared statement on a translation copy.
 *
 * @internal
 */
final class ImplicitJoinResolver
{
	/** @var array<int, Scope> Scope of each predicate appended to the execution copy. */
	private array $scopeItems = [];

	public function scopeOf(ConditionItem $item): ?Scope
	{
		return $this->scopeItems[spl_object_id($item)] ?? null;
	}

	public function resolve(SelectQuery $query, ScopeContext $context): SelectQuery
	{
		$from = $query->getFrom();
		if (! $from instanceof CollectionInterface) {
			// Derived levels have no collection or relation loaders. Their inner SELECT
			// gets its own scope and resolution pass when translated.
			return $query;
		}
		if ($query->getRelationRefs() === [] && $context->isEmpty() && $query->getJoins() === []) {
			return $query;
		}

		// Scope predicates can register new relation references on their source.
		$working = $query->copy();
		$activeScopes = array_values($context->activeForSource($working));
		$scopes = $context->conditionsFor($working);

		// Inspect the statement clauses so separate load configuration stays out of the plan.
		$refs = [];
		$observe = static function (QuerySourceInterface $source) use ($working, &$refs): void {
			if ($source instanceof RelationRef && $source->getQuery() === $working) {
				$refs[spl_object_id($source)] = $source;
			}
		};
		// Nested statements resolve their local RelationRefs at their own level.
		$nested = static function (): void {
		};
		$inspect = SourceMap::inspecting($observe, $nested);
		foreach ($working->getSelections()->getAll() as $item) {
			$item->assertSource($working);
			$expression = $item->getExpression();
			if ($expression instanceof RepresentationNodeInterface) {
				throw UnsupportedQueryException::forQuery($query, "Selection '{$expression->getPath()}' requires query preparation before SQL translation.");
			}
			if ($expression instanceof StarExpression) {
				$observe($expression->getSource());
			} else {
				$expression->rebind($inspect);
			}
		}
		foreach ([$working->getConditions(), $scopes->getAll(), $working->getGroups(),
			$working->getHavingConditions(), $working->getSorts()] as $clause) {
			foreach ($clause as $node) {
				$node->rebind($inspect);
			}
		}

		// Loaders materialize the ancestors and reuse joins prepared during row assembly.
		$resolved = [];
		foreach ($refs as $ref) {
			try {
				$ref->getJoinedSource();
			} catch (RelationLoaderException $e) {
				throw UnsupportedQueryException::forQuery($query, $e->getMessage());
			}
			for ($cursor = $ref; $cursor !== null; $cursor = $cursor->getParentRelation()) {
				$resolved[spl_object_id($cursor)] = $cursor;
			}
		}

		// ON predicates can refer to relation joins already available at this point.
		$available = [];
		$on = SourceMap::inspecting(
			static function (QuerySourceInterface $source) use (&$available, &$resolved): void {
				if ($source instanceof RelationRef) {
					if (! $source->hasJoinedSource() || ! isset($available[spl_object_id($source->getJoinedSource())])) {
						throw UnsupportedQueryException::forReason(sprintf(
							'cannot use unresolved relation path "%s" inside ON conditions',
							implode('.', $source->getPath()),
						));
					}
					$resolved[spl_object_id($source)] = $source;
				}
			},
			$nested,
		);
		foreach ($working->getJoins() as $join) {
			foreach ($join->getConditions() as $condition) {
				$condition->rebind($on);
			}
			$available[spl_object_id($join)] = true;
		}

		if ($resolved === [] && $scopes->count() === 0) {
			return $working;
		}

		// Rebind statement expressions to joins after applying the root scopes once.
		$context = $context->withRootScopes($from, ScopeSet::empty());
		$target = new SelectQuery($from, scopeContext: $context);
		$map = SourceMap::of($working, $target);
		foreach ($working->getJoins() as $join) {
			$copy = $target->join($join->getCollection(), $join->getType(), $join->getName(), $map->remap($join->getSource()));
			$preserve = $join->getPreserveParentScopeCollections();
			if ($preserve !== []) {
				$copy->preserveParentWhenScoped(...$preserve);
			}
			$map = $map->with($join, $copy);
		}
		foreach ($resolved as $ref) {
			$map = $ref->bindJoins($map);
		}
		foreach ($working->getJoins() as $join) {
			$join->rebind($map);
		}

		$target->getSelections()->clear();
		$target->getSelections()->merge($working->getSelections()->projectTo($map));
		foreach ([$working->getConditionList(), $scopes] as $list) {
			foreach ($list->rebind($map)->getItems() as $index => $item) {
				if ($list === $scopes) {
					$this->scopeItems[spl_object_id($item)] = $activeScopes[$index];
				}
				$target->getConditionList()->addItem($item);
			}
		}
		foreach ($working->getGroups() as $group) {
			$target->groupBy($group->rebind($map));
		}
		foreach ($working->getHavingConditions() as $having) {
			$target->having($having->rebind($map));
		}
		foreach ($working->getSorts() as $sort) {
			$target->orderBy($sort->rebind($map));
		}

		return $target->limit($working->getLimit())->offset($working->getOffset());
	}
}
