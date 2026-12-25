<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Record\ReadBatch;

/** Logical fragments and associations local to one execution. */
final class LoadStore
{
	private ?ReadBatch $batch = null;

	/** @var array<int, array<int, array<int, ResultRecord>>> */
	private array $owners = [];

	/** @var array<int, array<int, ResultRecord>> */
	private array $pending = [];

	/** @internal */
	public function batch(): ReadBatch
	{
		return $this->batch ??= new ReadBatch();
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
		if ($load->link === null && $load->selection->getRelationPath()->destination === null) {
			throw new RelationLoaderException("Use putTarget() with a resolved destination for {$load->label()}.");
		}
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
		$load->correlate($record, [$owner]);
	}

	/** @internal Correlate only after all enrichment passes have finished. */
	public function finish(Load $load): void
	{
		$id = spl_object_id($load);
		if (! isset($this->pending[$id])) {
			return;
		}
		$required = $load->getRequiredFieldNames();
		foreach ($this->pending[$id] as $key => $record) {
			$fields = $record->fields();
			foreach ($required as $field) {
				if (! array_key_exists($field, $fields)) {
					throw LoadRuntimeException::missingRecordField($field);
				}
			}
			$load->correlate($record, $this->owners[$id][$key] ?? []);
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
