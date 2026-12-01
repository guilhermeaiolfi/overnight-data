<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\SessionContext;

final class TrackedRecordResolver
{
	public function resolve(
		PersistenceContext $context,
		RelationInterface $relation,
		RecordState $record,
		string $role,
	): RecordState {
		return $this->resolveInSession($context->getSession(), $relation, $record, $role);
	}

	public function resolveInSession(
		SessionContext $context,
		RelationInterface $relation,
		RecordState $record,
		string $role,
	): RecordState {
		$stored = $context->getRecords()->getByStateHash($record->getStateHash());
		if ($stored !== $record) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' %s RecordState is not managed by the session.",
				$relation->getName(),
				$role,
			));
		}

		return $record;
	}
}
