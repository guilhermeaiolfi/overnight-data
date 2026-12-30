<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Sync\Synchronizer;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Tag\TagSet;

/**
 * Immutable snapshot of a collective write scheduled via BulkBuilder::update()/delete().
 * Materialized into a ChangeSet only during Synchronizer::synchronize() on each attempt.
 */
final readonly class PendingBulkWrite
{
	/**
	 * @param array<string, mixed> $values
	 * @param list<array{condition: ConditionInterface, tags: TagSet, explicit: bool, meta: array<string, mixed>}> $conditions
	 */
	public function __construct(
		public ChangeOperation $operation,
		public CollectionInterface $collection,
		public array $values,
		public array $conditions,
		public bool $allowAll,
	) {
	}

	public function toChangeSet(): ChangeSet
	{
		$cs = $this->operation === ChangeOperation::Update
			? ChangeSet::update($this->collection)->set($this->values)
			: ChangeSet::delete($this->collection);

		if ($this->allowAll) {
			$cs->all();
		}

		foreach ($this->conditions as $entry) {
			if ($entry['explicit']) {
				$cs->addExplicitConditions([$entry['condition']], $entry['tags'], $entry['meta']);
			} else {
				$cs->getConditions()->add($entry['condition'], $entry['tags'], $entry['meta']);
			}
		}

		return $cs;
	}
}
