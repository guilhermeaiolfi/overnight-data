<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\ValueRef;

/**
 * Computes execution order over PlannedWrites, enforcing acyclicity on hard
 * ordering and unresolved generated-key dependencies.
 *
 * @internal
 */
final class FlushWriteOrderer
{
	/**
	 * @param array<string, PlannedWrite> $nodes
	 * @param array<string, array{before: list<RowTarget|int>, after: list<RowTarget|int>}> $nodeConstraints
	 * @param array<string, int> $nodeOrder
	 * @param callable(RowTarget|int): ?string $resolveTargetKey
	 * @return list<string>
	 */
	public function order(
		array $nodes,
		array $nodeConstraints,
		array $nodeOrder,
		callable $resolveTargetKey,
	): array {
		if ($nodes === []) {
			return [];
		}

		/** @var array<string, array<string, true>> $hardEdges */
		$hardEdges = [];
		/** @var array<string, array<string, true>> $valueRefEdges */
		$valueRefEdges = [];
		/** @var list<array{0: string, 1: string}> $softCandidates */
		$softCandidates = [];

		foreach ($nodes as $bucketKey => $node) {
			$constraints = $nodeConstraints[$bucketKey] ?? ['before' => [], 'after' => []];
			foreach ($constraints['after'] as $afterTarget) {
				$depKey = $resolveTargetKey($afterTarget);
				if ($depKey !== null && $depKey !== $bucketKey && isset($nodes[$depKey])) {
					$hardEdges[$depKey][$bucketKey] = true;
				}
			}

			foreach ($constraints['before'] as $beforeTarget) {
				$afterKey = $resolveTargetKey($beforeTarget);
				if ($afterKey !== null && $afterKey !== $bucketKey && isset($nodes[$afterKey])) {
					$hardEdges[$bucketKey][$afterKey] = true;
				}
			}

			$allValues = [...array_values($node->values), ...array_values($node->uniqueIdentity)];
			foreach ($node->deferredValueAgreements as $agreement) {
				$allValues[] = $agreement['value'];
			}

			foreach ($allValues as $value) {
				if (! $value instanceof ValueRef) {
					continue;
				}

				$srcRecord = $value->getRecord();
				$srcKey = 'r:' . $srcRecord->getStateHash();
				if (! isset($nodes[$srcKey])) {
					continue;
				}

				$srcField = $value->getField();
				$srcWrite = $nodes[$srcKey];

				if ($srcKey === $bucketKey) {
					if ($this->isSameRowReferenceUnresolved($srcField, $srcWrite)) {
						throw new StateException(sprintf(
							"Circular unresolved key dependency on '%s' record '%s'.",
							$node->collection->getName(),
							$srcRecord->getStateHash(),
						));
					}

					continue;
				}

				if ($this->isFieldDeferredOnWrite($srcField, $srcWrite)) {
					$hardEdges[$srcKey][$bucketKey] = true;
					$valueRefEdges[$srcKey][$bucketKey] = true;
				} else {
					$softCandidates[] = [$srcKey, $bucketKey];
				}
			}
		}

		$this->assertAcyclic($hardEdges, $valueRefEdges);

		$edges = $hardEdges;
		foreach ($softCandidates as [$srcKey, $dstKey]) {
			if (isset($edges[$srcKey][$dstKey]) || $this->canReach($dstKey, $srcKey, $edges)) {
				continue;
			}

			$edges[$srcKey][$dstKey] = true;
		}

		$inDegree = [];
		foreach (array_keys($nodes) as $key) {
			$inDegree[$key] = 0;
		}
		foreach ($edges as $targets) {
			foreach ($targets as $to => $_) {
				++$inDegree[$to];
			}
		}

		$sortWave = static function (array &$wave) use ($nodes, $nodeOrder): void {
			usort($wave, static function (string $left, string $right) use ($nodes, $nodeOrder): int {
				$leftUnique = $nodes[$left]->record === null ? 1 : 0;
				$rightUnique = $nodes[$right]->record === null ? 1 : 0;

				return ($leftUnique <=> $rightUnique) ?: ($nodeOrder[$left] <=> $nodeOrder[$right]);
			});
		};

		$wave = [];
		foreach ($inDegree as $key => $deg) {
			if ($deg === 0) {
				$wave[] = $key;
			}
		}
		$sortWave($wave);

		$ordered = [];
		while ($wave !== []) {
			$nextWave = [];
			foreach ($wave as $key) {
				$ordered[] = $key;
				foreach (array_keys($edges[$key] ?? []) as $next) {
					if (--$inDegree[$next] === 0) {
						$nextWave[] = $next;
					}
				}
			}
			$sortWave($nextWave);
			$wave = $nextWave;
		}

		return $ordered;
	}

	private function isSameRowReferenceUnresolved(string $field, PlannedWrite $write): bool
	{
		$selfHash = $write->record?->getStateHash();
		$visited = [];
		$cursor = $field;

		while (true) {
			if (isset($visited[$cursor])) {
				return true;
			}
			$visited[$cursor] = true;

			if ($this->isGeneratedField($write->collection, $cursor, $write->operation)) {
				return true;
			}

			if (array_key_exists($cursor, $write->values)) {
				$value = $write->values[$cursor];
				if ($value === null) {
					return true;
				}
				if (! $value instanceof ValueRef) {
					return false;
				}
				if ($selfHash !== null && $value->getRecord()->getStateHash() === $selfHash) {
					$cursor = $value->getField();

					continue;
				}

				return false;
			}

			if ($write->record !== null && $write->record->hasValue($cursor)) {
				$existing = $write->record->getValue($cursor);

				return $existing === null || $existing instanceof ValueRef;
			}

			return true;
		}
	}

	private function isFieldDeferredOnWrite(string $field, PlannedWrite $write): bool
	{
		if ($write->operation === RowEffectOperation::Insert) {
			if (! array_key_exists($field, $write->values)) {
				return true;
			}

			$val = $write->values[$field];

			return $val === null || $val instanceof ValueRef;
		}

		if ($write->operation === RowEffectOperation::Update) {
			return array_key_exists($field, $write->values) || $this->isGeneratedField($write->collection, $field, RowEffectOperation::Update);
		}

		return false;
	}

	private function isGeneratedField(CollectionInterface $collection, string $fieldName, RowEffectOperation $operation): bool
	{
		$field = $collection->getField($fieldName);
		if ($field === null) {
			return false;
		}

		return match ($operation) {
			RowEffectOperation::Insert => $field->isGeneratedWhen(When::INSERT),
			RowEffectOperation::Update => $field->isGeneratedWhen(When::UPDATE),
			RowEffectOperation::Delete => false,
		};
	}

	/**
	 * @param array<string, array<string, true>> $edges
	 * @param array<string, array<string, true>> $valueRefEdges
	 */
	private function assertAcyclic(array $edges, array $valueRefEdges): void
	{
		$state = [];
		$parent = [];

		foreach (array_keys($edges) as $node) {
			if (! isset($state[$node])) {
				$this->visitCycleCheck($node, $edges, $valueRefEdges, $state, $parent);
			}
		}
	}

	/**
	 * @param array<string, array<string, true>> $edges
	 * @param array<string, array<string, true>> $valueRefEdges
	 * @param array<string, int> $state
	 * @param array<string, string> $parent
	 */
	private function visitCycleCheck(
		string $node,
		array $edges,
		array $valueRefEdges,
		array &$state,
		array &$parent,
	): void {
		$state[$node] = 1;

		foreach (array_keys($edges[$node] ?? []) as $next) {
			$nextState = $state[$next] ?? 0;
			if ($nextState === 1) {
				$hasRefEdge = isset($valueRefEdges[$node][$next]);
				$cursor = $node;
				while ($cursor !== $next && isset($parent[$cursor])) {
					$prev = $parent[$cursor];
					if (isset($valueRefEdges[$prev][$cursor])) {
						$hasRefEdge = true;
					}
					$cursor = $prev;
				}

				if ($hasRefEdge) {
					throw new StateException('Circular unresolved generated-key dependency detected across relation edits.');
				}

				throw new InvalidCommandException('Cannot flush records because planned writes form a cyclic ordering dependency.');
			}

			if ($nextState === 0) {
				$parent[$next] = $node;
				$this->visitCycleCheck($next, $edges, $valueRefEdges, $state, $parent);
			}
		}

		$state[$node] = 2;
	}

	/**
	 * @param array<string, array<string, true>> $edges
	 */
	private function canReach(string $start, string $target, array $edges): bool
	{
		if ($start === $target) {
			return true;
		}

		$visited = [$start => true];
		$queue = [$start];
		while ($queue !== []) {
			$current = array_shift($queue);
			foreach (array_keys($edges[$current] ?? []) as $next) {
				if ($next === $target) {
					return true;
				}
				if (! isset($visited[$next])) {
					$visited[$next] = true;
					$queue[] = $next;
				}
			}
		}

		return false;
	}
}
