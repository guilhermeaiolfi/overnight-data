<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Validation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;

final class AcyclicRecordDependenciesRule implements PersistencePlanRuleInterface
{
	public function validate(PersistenceContext $context): void
	{
		$edges = [];
		$activeHashes = [];

		foreach ($context->getRecords()->getAll() as $record) {
			if ($record->isClean()) {
				continue;
			}

			$targetHash = $record->getStateHash();
			$activeHashes[$targetHash] = true;
			$values = array_values($record->getWriteIdentity());
			if (! $record->isRemoved()) {
				$values = [...$values, ...array_values($record->getValues())];
			}
			foreach ($values as $value) {
				if (! $value instanceof ValueRef) {
					continue;
				}
				foreach ($value->getUnresolvedSources() as ['record' => $source]) {
					if (! $source->isClean() && ! $source->isRemoved()) {
						$this->addDependencyEdge($edges, $source, $record, $targetHash);
					}
				}
			}
		}

		foreach ($context->getRecordDependencies() as $afterHash => $beforeHashes) {
			if (! isset($activeHashes[$afterHash])) {
				continue;
			}

			foreach ($beforeHashes as $beforeHash => $_) {
				if (! isset($activeHashes[$beforeHash]) || $beforeHash === $afterHash) {
					continue;
				}

				$edges[$beforeHash][$afterHash] = true;
			}
		}

		$visitState = [];
		foreach (array_keys($edges) as $node) {
			if (! isset($visitState[$node])) {
				$this->detectCycleFrom($node, $edges, $visitState);
			}
		}
	}

	/**
	 * @param array<string, array<string, true>> $edges
	 */
	private function addDependencyEdge(
		array &$edges,
		RecordState $source,
		RecordState $target,
		string $targetHash,
	): void {
		$sourceHash = $source->getStateHash();
		if ($sourceHash === $targetHash) {
			throw new StateException(sprintf(
				"Circular unresolved key dependency on '%s' record '%s'.",
				$target->getCollection()->getName(),
				$targetHash,
			));
		}

		$edges[$sourceHash][$targetHash] = true;
	}

	/**
	 * @param array<string, array<string, true>> $edges
	 * @param array<string, int> $visitState 1 = visiting, 2 = visited
	 */
	private function detectCycleFrom(string $node, array $edges, array &$visitState): void
	{
		$visitState[$node] = 1;
		foreach (array_keys($edges[$node] ?? []) as $next) {
			$nextState = $visitState[$next] ?? 0;
			if ($nextState === 1) {
				throw new StateException('Circular unresolved generated-key dependency detected across relation edits.');
			}
			if ($nextState === 0) {
				$this->detectCycleFrom($next, $edges, $visitState);
			}
		}
		$visitState[$node] = 2;
	}
}
