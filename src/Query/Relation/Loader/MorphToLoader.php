<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use ON\Data\Definition\Relation\MorphToRelation;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Expression\StarExpression;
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
		$this->assertOriginLength($ref, 1);
		$relation = $ref->getDefinition();
		$this->assertSupportedRelationConstraints($ref);
		$selections = $ref->getSelections()->getAll();
		$star = count($selections) === 1 ? $selections[0]->getExpression() : null;
		if (! $star instanceof StarExpression || $star->getSource() !== $ref
			|| ! $relation instanceof MorphToRelation || $runtime->getLoadStrategy($branch) !== LoadStrategy::SEPARATE_QUERY
			|| $ref->getConditions() !== [] || $ref->getSorts() !== [] || $ref->getLimit() !== null || $ref->hasOffset()) {
			throw new RelationLoaderException('MorphTo requires a separate query with the default target selection.');
		}
		$branch->getParent()->requireFields([$relation->getDiscriminator(), ...$relation->getInnerKeys()]);
		$runtime->continueWith($branch, function (RelationLoadBranch $branch, LoadRuntime $runtime) use ($relation): void {
			$this->loadTargets($relation, $branch, $runtime);
		});
	}

	private function loadTargets(MorphToRelation $relation, RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$links = [];
		$groups = [];
		$fields = $relation->getInnerKeys();
		foreach ($branch->getParent()->getRecords() as $owner) {
			$type = $owner->values[$relation->getDiscriminator()] ?? null;
			$tuple = KeyEncoder::extractTuple($fields, $owner->values);
			if ($type === null || $tuple === null) {
				continue;
			}
			$link = $links[KeyEncoder::encodeValue($type)] ??= $branch->getRelationRef()->getOrigin()->link(0, $owner->values);
			$id = spl_object_id($link->target);
			$key = KeyEncoder::encodeTuple($tuple);
			$groups[$id]['link'] = $link;
			$groups[$id]['references'][$key] = array_combine($fields, $tuple);
			$groups[$id]['owners'][$key][] = $owner;
		}

		$name = $branch->getRelationRef()->getName();
		foreach ($groups as ['link' => $link, 'references' => $references, 'owners' => $owners]) {
			[$query, $visible] = $runtime->targetQuery($branch, $link->target);
			$right = $link->keys->getRightFields();
			$selection = array_unique([...$visible, ...$right]);
			$query->select(...array_map($query->field(...), $selection));
			$public = array_fill_keys($visible, true);
			$collect = static function (RelationLoadBranch $branch, array $row) use ($right, $public, $owners, $name): ?ResultRecord {
				$tuple = KeyEncoder::extractTuple($right, $row);
				if ($tuple === null) {
					return null;
				}
				$record = new ResultRecord($row, $public);
				foreach ($owners[KeyEncoder::encodeTuple($tuple)] ?? [] as $owner) {
					$owner->children[$name] = $record;
				}

				return $record;
			};
			foreach (array_chunk($references, $this->separateQueryBatchSize()) as $chunk) {
				RelationKeyQuery::filterRightByLeftReferences($link->keys, $query, $query, $chunk);
				$runtime->execute($branch, $query, $collect);
			}
		}
	}
}
