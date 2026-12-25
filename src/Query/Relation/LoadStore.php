<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Record\ReadBatch;

/** Logical fragments and associations local to one execution. */
final class LoadStore
{
	/** @internal */
	public readonly ReadBatch $batch;

	/** @var array<int, array<int, ResultRecord>> */
	private array $pending = [];

	public function __construct(/** @internal */ public readonly ?LoadRuntime $observations = null)
	{
		$this->batch = new ReadBatch();
	}

	/** @return list<int|string|array<string, scalar>> */
	public function references(Load $load): array
	{
		$this->check($load);
		$fields = $load->selection->getRelationPath()->ownerKeyPairing()->getLeftFields();
		$tuples = $load->parent->getDistinctKeyValues($fields);

		return count($fields) === 1 ? array_column($tuples, $fields[0]) : $tuples;
	}

	/** @param array<string, mixed> $fields */
	public function put(Load $load, array $fields, ?ResultRecord $owner = null): ResultRecord
	{
		$this->check($load);
		$record = $load->ingestRecord($fields) ?? throw new RelationLoaderException("Missing identity on {$load->label()}.");
		if ($owner !== null) {
			$load->attach($owner, $record);
		} else {
			$this->pending[spl_object_id($load)][spl_object_id($record)] = $record;
		}

		return $record;
	}

	/** @internal Correlate only after all enrichment passes have finished. */
	public function finish(Load $load): void
	{
		$id = spl_object_id($load);
		if (! isset($this->pending[$id])) {
			return;
		}
		$keys = $load->selection->getRelationPath()->ownerKeyPairing();
		foreach ($this->pending[$id] as $record) {
			$tuple = KeyEncoder::extractTuple($keys->getRightFields(), $record->values());
			if ($tuple === null) {
				continue;
			}
			foreach ($load->parent->findRecordsByKey($keys->getLeftFields(), $tuple) as $owner) {
				$load->attach($owner, $record);
			}
		}
		unset($this->pending[$id]);
	}

	private function check(Load $load): void
	{
		if ($load->store !== $this) {
			throw new RelationLoaderException("Foreign load for {$load->label()}.");
		}
	}
}
