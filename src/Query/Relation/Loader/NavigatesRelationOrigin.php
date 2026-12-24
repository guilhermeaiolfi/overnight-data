<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationResultSourceInterface;
use ON\Data\Definition\Relation\RelationSchemaResolverInterface;
use ON\Data\Record\Record;
use ON\Data\Record\RecordIndexInterface;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RelationOrigin;

trait NavigatesRelationOrigin
{
	public function navigate(RelationInterface $relation, Record $owner, RecordIndexInterface $index): array
	{
		$unknown = ['members' => [], 'coverage' => RelationLoadKnowledge::Unknown];
		$origin = new RelationOrigin($relation);
		if (! $origin->hasFixedTarget()) {
			return $unknown;
		}
		$many = false;
		foreach ($origin->steps as $step) {
			if (! $step instanceof RelationSchemaResolverInterface || $step->isDynamic()
				|| ($step instanceof RelationResultSourceInterface && $step->hasResultFilter())
				|| $step->getWhere() !== [] || $step->getOrderBy() !== []) {
				return $unknown;
			}
		}
		$links = $origin->fixedLinks();
		foreach ($links as $link) {
			$many = $many || $link->cardinality->isMany();
		}
		if ($many !== $relation->getCardinality()->isMany()) {
			return $unknown;
		}

		$result = $index->follow($owner, $links[0]);
		foreach (array_slice($links, 1) as $link) {
			$members = [];
			foreach ($result['members'] as $source) {
				$next = $index->follow($source, $link);
				if ($next['coverage'] !== RelationLoadKnowledge::Full) {
					$result['coverage'] = RelationLoadKnowledge::Partial;
				}
				foreach ($next['members'] as $member) {
					$members[spl_object_id($member)] = $member;
				}
			}
			$result['members'] = array_values($members);
		}

		return $result;
	}
}
