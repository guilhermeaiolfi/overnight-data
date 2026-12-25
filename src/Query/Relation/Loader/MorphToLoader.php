<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use ON\Data\Definition\Relation\MorphToRelation;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Relation\KeyEncoder;
use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\Relation\LoadStrategy;
use ON\Data\Query\Relation\RelationKeyQuery;
use ON\Data\Query\Relation\RelationLoadBranch;
use ON\Data\Query\Relation\ResultRecord;

final class MorphToLoader extends AbstractLoader
{
	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$ref = $branch->getRelationRef();
		$this->assertPathLength($ref, 1);
		$relation = $ref->getDefinition();
		$this->assertSupportedRelationConstraints($ref);
		if (! $relation instanceof MorphToRelation || $runtime->getLoadStrategy($branch) !== LoadStrategy::SEPARATE_QUERY
			|| $ref->getConditions() !== [] || $ref->getSorts() !== [] || $ref->getLimit() !== null || $ref->hasOffset()) {
			throw new RelationLoaderException('MorphTo requires a separate query without filters, sorting or pagination.');
		}
		$runtime->continueWith($branch, function (RelationLoadBranch $branch, LoadRuntime $runtime) use ($relation): void {
			$this->loadTargets($relation, $branch, $runtime);
		});
	}

	private function loadTargets(MorphToRelation $relation, RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relationPath = $branch->getRelationRef()->getRelationPath();
		$links = [];
		$groups = [];
		$fields = $relation->getInnerKeys();
		foreach ($branch->getParent()->getRecords() as $owner) {
			$type = $owner->values[$relation->getDiscriminator()] ?? null;
			$tuple = KeyEncoder::extractTuple($fields, $owner->values);
			if ($type === null || $tuple === null) {
				continue;
			}
			$link = $links[KeyEncoder::encodeValue($type)] ??= $relationPath->resolveStep(0, $owner->values);
			$id = spl_object_id($link->target);
			$key = KeyEncoder::encodeTuple($tuple);
			$groups[$id]['link'] = $link;
			$groups[$id]['references'][$key] = array_combine($fields, $tuple);
			$groups[$id]['owners'][$key][] = $owner;
		}

		$name = $branch->getRelationRef()->getName();
		foreach ($groups as ['link' => $link, 'references' => $references, 'owners' => $owners]) {
			$query = $runtime->targetQuery($branch, $link->target);
			$right = $link->keys->getRightFields();
			foreach (array_chunk($references, $this->separateQueryBatchSize()) as $chunk) {
				RelationKeyQuery::filterRightByLeftReferences($link->keys, $query, $query, $chunk);
				foreach ($runtime->targetRows($query) as [$identity, $row]) {
					$tuple = KeyEncoder::extractTuple($right, $identity);
					if ($tuple === null) {
						throw new RelationLoaderException('Missing dynamic destination identity.');
					}
					$record = new ResultRecord($identity, projection: $row);
					foreach ($owners[KeyEncoder::encodeTuple($tuple)] ?? [] as $owner) {
						$owner->children[$name] = $record;
					}
				}
			}
		}
	}
}
