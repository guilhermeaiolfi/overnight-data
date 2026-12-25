<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Record\ReadBatch;

/** Logical fragments and associations local to one execution. */
final class LoadStore
{
	/** @internal */
	public readonly ReadBatch $batch;

	/** @var array<int, array<int, array<int, ResultRecord>>> */
	private array $owners = [];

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
		$fields = $load->keys()->getLeftFields();
		$tuples = $load->parent->getDistinctKeyValues($fields);

		return count($fields) === 1 ? array_column($tuples, $fields[0]) : $tuples;
	}

	/** @param array<string, mixed> $fields */
	public function put(Load $load, array $fields, ?ResultRecord $owner = null): ResultRecord
	{
		$this->check($load);
		$record = $load->ingestRecord($fields) ?? throw new RelationLoaderException("Missing identity on {$load->label()}.");
		$id = spl_object_id($load);
		$key = spl_object_id($record);
		$this->pending[$id][$key] = $record;
		if ($owner !== null) {
			$this->owners[$id][$key][spl_object_id($owner)] = $owner;
		}

		return $record;
	}

	/** A deferred target has already assembled its own read-only projection. */
	public function putTarget(Load $load, ResultRecord $owner, CollectionInterface $target, array $fields, array $projection): void
	{
		$this->check($load);
		if ($load->selection->getRelationPath()->destination !== null || $load->resolve($owner)?->target !== $target) {
			throw new RelationLoaderException("Invalid destination for {$load->label()}.");
		}
		$record = $load->ingestRecord($fields, $target, $projection) ?? throw new RelationLoaderException('Missing dynamic destination identity.');
		$load->attach($owner, $record);
	}

	/** @internal Correlate only after all enrichment passes have finished. */
	public function finish(Load $load): void
	{
		$id = spl_object_id($load);
		if (! isset($this->pending[$id])) {
			return;
		}
		foreach ($this->pending[$id] as $key => $record) {
			if (isset($this->owners[$id][$key])) {
				foreach ($this->owners[$id][$key] as $owner) {
					$load->attach($owner, $record);
				}

				continue;
			}

			try {
				$keys = $load->keys();
			} catch (LogicException $error) {
				throw new RelationLoaderException("Supply an explicit owner for {$load->label()} without a key pairing.", previous: $error);
			}
			$tuple = KeyEncoder::extractTuple($keys->getRightFields(), $record->fields());
			if ($tuple === null) {
				continue;
			}
			foreach ($load->parent->findRecordsByKey($keys->getLeftFields(), $tuple) as $owner) {
				$load->attach($owner, $record);
			}
		}
		unset($this->pending[$id], $this->owners[$id]);
	}

	private function check(Load $load): void
	{
		if ($load->store !== $this) {
			throw new RelationLoaderException("Foreign load for {$load->label()}.");
		}
	}
}
