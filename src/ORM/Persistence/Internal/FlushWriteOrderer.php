<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Internal;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Persistence\RowTarget;
use ON\Data\ORM\Record\ValueRef;

/**
 * Computes execution order over row effects, enforcing acyclicity on hard
 * ordering and unresolved generated-key dependencies.
 *
 * @internal
 */
final class FlushWriteOrderer
{
	/**
	 * @param array<int, RowEffect> $nodes
	 * @param array<int, int> $nodeOrder
	 * @param callable(RowTarget|int): list<int> $resolveTargetIds
	 * @return list<int>
	 */
	public function order(
		array $nodes,
		array $nodeOrder,
		callable $resolveTargetIds,
	): array {
		if ($nodes === []) {
			return [];
		}

		/** @var array<int, array<int, true>> $hardEdges */
		$hardEdges = [];
		/** @var array<int, array<int, true>> $valueRefEdges */
		$valueRefEdges = [];
		/** @var list<array{0: int, 1: int}> $softCandidates */
		$softCandidates = [];
		/** @var array<string, list<int>> $recordChains */
		$recordChains = [];
		/** @var array<string, int> $recordInsertIds */
		$recordInsertIds = [];

		foreach ($nodes as $writeId => $node) {
			if ($node->record !== null) {
				$hash = $node->record->getStateHash();
				if ($node->operation === RowEffectOperation::Insert) {
					$recordInsertIds[$hash] = $writeId;
				}
				if (isset($recordChains[$hash])) {
					$prevId = $recordChains[$hash][array_key_last($recordChains[$hash])];
					$softCandidates[] = [$prevId, $writeId];
				}
				$recordChains[$hash][] = $writeId;
			}

			foreach ($node->after as $afterTarget) {
				foreach ($resolveTargetIds($afterTarget) as $depId) {
					if ($depId !== $writeId && isset($nodes[$depId])) {
						$hardEdges[$depId][$writeId] = true;
					}
				}
			}

			foreach ($node->before as $beforeTarget) {
				foreach ($resolveTargetIds($beforeTarget) as $afterId) {
					if ($afterId !== $writeId && isset($nodes[$afterId])) {
						$hardEdges[$writeId][$afterId] = true;
					}
				}
			}

			$allValues = [...array_values($node->values), ...array_values($node->uniqueIdentity)];
			foreach ($node->valueAgreements as $agreement) {
				$allValues[] = $agreement['value'];
			}

			foreach ($allValues as $value) {
				if (! $value instanceof ValueRef) {
					continue;
				}

				$srcRecord = $value->getRecord();
				$srcField = $value->getField();

				foreach ($resolveTargetIds(RowTarget::record($srcRecord)) as $srcId) {
					if (! isset($nodes[$srcId])) {
						continue;
					}

					$srcWrite = $nodes[$srcId];

					if ($srcId === $writeId) {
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
						$hardEdges[$srcId][$writeId] = true;
						$valueRefEdges[$srcId][$writeId] = true;
					} else {
						$softCandidates[] = [$srcId, $writeId];
					}
				}
			}
		}

		foreach ($recordInsertIds as $hash => $insertId) {
			foreach ($recordChains[$hash] as $memberId) {
				if ($memberId !== $insertId) {
					$hardEdges[$insertId][$memberId] = true;
				}
			}
		}

		$this->assertAcyclic($hardEdges, $valueRefEdges);

		$edges = $hardEdges;
		foreach ($softCandidates as [$srcId, $dstId]) {
			if (isset($edges[$srcId][$dstId]) || $this->canReach($dstId, $srcId, $edges)) {
				continue;
			}

			$edges[$srcId][$dstId] = true;
		}

		$inDegree = [];
		foreach (array_keys($nodes) as $id) {
			$inDegree[$id] = 0;
		}
		foreach ($edges as $targets) {
			foreach ($targets as $to => $_) {
				++$inDegree[$to];
			}
		}

		$sortWave = static function (array &$wave) use ($nodes, $nodeOrder): void {
			usort($wave, static function (int $left, int $right) use ($nodes, $nodeOrder): int {
				$leftUnique = $nodes[$left]->record === null ? 1 : 0;
				$rightUnique = $nodes[$right]->record === null ? 1 : 0;

				return ($leftUnique <=> $rightUnique) ?: ($nodeOrder[$left] <=> $nodeOrder[$right]);
			});
		};

		$wave = [];
		foreach ($inDegree as $id => $deg) {
			if ($deg === 0) {
				$wave[] = $id;
			}
		}
		$sortWave($wave);

		$ordered = [];
		while ($wave !== []) {
			$nextWave = [];
			foreach ($wave as $id) {
				$ordered[] = $id;
				foreach (array_keys($edges[$id] ?? []) as $next) {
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

	private function isSameRowReferenceUnresolved(string $field, RowEffect $write): bool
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

	private function isFieldDeferredOnWrite(string $field, RowEffect $write): bool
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
	 * @param array<int, array<int, true>> $edges
	 * @param array<int, array<int, true>> $valueRefEdges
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
	 * @param array<int, array<int, true>> $edges
	 * @param array<int, array<int, true>> $valueRefEdges
	 * @param array<int, int> $state
	 * @param array<int, int> $parent
	 */
	private function visitCycleCheck(
		int $node,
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
	 * @param array<int, array<int, true>> $edges
	 */
	private function canReach(int $start, int $target, array $edges): bool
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
