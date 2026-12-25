<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use Closure;
use ON\Data\Definition\Relation\RelationSchemaResolverInterface;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Relation\KeyEncoder;
use ON\Data\Query\Relation\Load;
use ON\Data\Query\Relation\LoadSql;
use ON\Data\Query\Relation\LoadStrategy;
use ON\Data\Query\Relation\RelationKeyQuery;
use ON\Data\Query\Relation\ResultRecord;
use ON\Data\Schema\RelationLoadKnowledge;

final class MorphToLoader extends AbstractLoader
{
	public function fetch(Load $branch): ?Closure
	{
		$runtime = $branch->sql;
		$branch->setCoverage(RelationLoadKnowledge::Full);
		$ref = $branch->selection;
		$this->assertPathLength($ref, 1);
		$relation = $ref->getDefinition();
		$this->assertSupportedRelationConstraints($ref);
		if (! $relation instanceof RelationSchemaResolverInterface || $ref->getRelationPath()->destination !== null || $branch->returnsMany()
			|| $runtime->strategy($branch) !== LoadStrategy::SEPARATE_QUERY
			|| $ref->getConditions() !== [] || $ref->getSorts() !== [] || $ref->getLimit() !== null || $ref->hasOffset()) {
			throw new RelationLoaderException('MorphTo requires a row-dependent singular relation and a separate query without filters, sorting or pagination.');
		}
		$branch->setRows([]);

		return null;
	}

	public function load(Load $branch): void
	{
		$this->loadTargets($branch, $branch->sql, $branch->getRelation()->getResolverFields());
	}

	/** @param list<string> $resolverFields */
	private function loadTargets(Load $branch, LoadSql $runtime, array $resolverFields): void
	{
		$relationPath = $branch->selection->getRelationPath();
		$groupByInput = [];
		$groups = [];
		$fields = $branch->selection->getDefinition()->getInnerKeys();
		foreach ($branch->parent->getRecords() as $owner) {
			$inputs = KeyEncoder::extractTuple($resolverFields, $owner->values());
			$reference = KeyEncoder::extractTuple($fields, $owner->values());
			if ($inputs === null || $reference === null) {
				continue;
			}
			// Resolver inputs keep their exact PHP types, unlike SQL key comparisons.
			$input = serialize($inputs);
			if (! isset($groupByInput[$input])) {
				$link = $relationPath->resolveStep(0, array_combine($resolverFields, $inputs));
				if ($link->cardinality->isMany() || ! $link->target->hasPrimaryKey() || $link->keys->getLeftFields() !== $fields) {
					throw new RelationLoaderException('MorphTo requires a singular link from the declared inner keys to a keyed destination.');
				}
				$id = serialize([spl_object_id($link->target), $link->keys->getPairs()]);
				$groupByInput[$input] = $id;
				$groups[$id]['link'] = $link;
			}
			$id = $groupByInput[$input];
			$key = KeyEncoder::encodeTuple($reference);
			$groups[$id]['references'][$key] = array_combine($fields, $reference);
			$groups[$id]['owners'][$key][] = $owner;
		}

		foreach ($groups as ['link' => $link, 'references' => $references, 'owners' => $owners]) {
			$query = $runtime->targetQuery($branch, $link->target);
			$right = $link->keys->getRightFields();
			foreach (array_chunk($references, $this->separateQueryBatchSize()) as $chunk) {
				RelationKeyQuery::filterRightByLeftReferences($link->keys, $query, $query, $chunk);
				foreach ($runtime->targetRows($query, $right) as [$values, $row]) {
					$tuple = KeyEncoder::extractTuple($right, $values);
					if ($tuple === null) {
						throw new RelationLoaderException('Missing dynamic destination identity.');
					}
					$record = new ResultRecord($values, projection: $row);
					foreach ($owners[KeyEncoder::encodeTuple($tuple)] ?? [] as $owner) {
						$branch->attach($owner, $record, resolved: $link);
					}
				}
			}
		}
	}
}
