<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;

final class TrackedRecordResolver
{
	public function resolve(
		PersistenceContext $context,
		RelationInterface $relation,
		RecordState $item,
		string $role,
		bool $checkCollection = true,
	): RecordState {
		$stored = $context->getRecords()->getByStateHash($item->getStateHash());
		if ($stored !== $item) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' %s RecordState is not managed by the session.",
				$relation->getName(),
				$role,
			));
		}

		if ($checkCollection) {
			$expectedCollection = $relation->getCollection()->getName();
			$actualCollection = $item->getCollection()->getName();
			if ($actualCollection !== $expectedCollection) {
				throw new RelationPersistenceException(sprintf(
					"Relation '%s' %s expects records from collection '%s', got '%s'.",
					$relation->getName(),
					$role,
					$expectedCollection,
					$actualCollection,
				));
			}
		}

		return $item;
	}
}
