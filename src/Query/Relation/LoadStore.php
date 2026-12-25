<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\Exception\RelationLoaderException;

/** Logical fragments and associations for one level. */
final class LoadStore
{
	/** @var array<int, array<int, ResultRecord>> */
	private array $owners = [];

	/** @var array<int, ResultRecord> */
	private array $pending = [];

	/** @internal */
	public function __construct(
		private readonly Load $load,
		private readonly LoadRuntime $runtime,
	) {
	}

	/** @return list<int|string|array<string, scalar>> */
	public function references(): array
	{
		$load = $this->load;
		$fields = $load->keys()->getLeftFields();
		$tuples = $load->parent->getDistinctKeyValues($fields);

		return count($fields) === 1 ? array_column($tuples, $fields[0]) : $tuples;
	}

	/** @param array<string, mixed> $fields */
	public function put(array $fields, ?ResultRecord $owner = null): ResultRecord
	{
		$load = $this->load;
		if ($load->link === null && $load->selection->getRelationPath()->destination === null) {
			throw new RelationLoaderException("Use putTarget() with a resolved destination for {$load->label()}.");
		}
		$record = $load->ingestRecord($fields) ?? throw new RelationLoaderException("Missing identity on {$load->label()}.");
		$key = spl_object_id($record);
		$this->pending[$key] = $record;
		if ($owner !== null) {
			$this->owners[$key][spl_object_id($owner)] = $owner;
		}

		return $record;
	}

	/** Extract declared logical fields. Keep expressions local to the projection. */
	public function extract(array $row): ?array
	{
		return $this->mappedRow($row)[0] ?? null;
	}

	/** @return array{array, array}|null */
	private function mappedRow(array $row): ?array
	{
		$load = $this->load;
		[$values, $extras] = $load->getFetchMapping()->splitRow($load, $row);
		$collection = $load->getCollection();
		if ($collection->hasPrimaryKey()) {
			$nulls = 0;
			$key = $collection->getPrimaryKey();
			foreach ($key as $field) {
				if (! array_key_exists($field, $values)) {
					throw LoadRuntimeException::missingRecordField($field);
				}
				if ($values[$field] === null) {
					++$nulls;
				}
			}
			if ($nulls === count($key) && $load->isJoinedAttachment()) {
				return null;
			}
			if ($nulls > 0) {
				throw new RelationLoaderException("Incomplete identity for {$load->label()}.");
			}
		} elseif ($load->isJoinedAttachment() && array_filter($values, static fn ($value) => $value !== null) === []) {
			return null;
		}

		return [$values, $extras];
	}

	/** Receive one mapped SQL row, including expressions and writable flat keys. */
	public function putRow(array $row, ?ResultRecord $owner = null): ?ResultRecord
	{
		$mapped = $this->mappedRow($row);
		if ($mapped === null) {
			return null;
		}
		[$fields, $extras] = $mapped;
		$load = $this->load;
		$record = $this->put($fields, $owner);
		if ($extras !== []) {
			$record->mergeProjection($extras);
		}
		if ($load->next !== null) {
			$load->captureExpressions($record, $row);
		}
		$this->runtime->observeFlatKeys($load, $row, $record);

		return $record;
	}

	/** A deferred target has already assembled its own read-only projection. */
	public function putTarget(ResultRecord $owner, CollectionInterface $target, array $fields, array $projection): void
	{
		$load = $this->load;
		if ($load->selection->getRelationPath()->destination !== null || $load->resolve($owner)?->target !== $target) {
			throw new RelationLoaderException("Invalid destination for {$load->label()}.");
		}
		$record = $load->ingestRecord($fields, $target, $projection) ?? throw new RelationLoaderException('Missing dynamic destination identity.');
		$load->correlate($record, [$owner]);
	}

	/** @internal Correlate only after all enrichment passes have finished. */
	public function finish(): void
	{
		if ($this->pending === []) {
			return;
		}
		$load = $this->load;
		$required = $load->getRequiredFieldNames();
		foreach ($this->pending as $key => $record) {
			$fields = $record->fields();
			foreach ($required as $field) {
				if (! array_key_exists($field, $fields)) {
					throw LoadRuntimeException::missingRecordField($field);
				}
			}
			$load->correlate($record, $this->owners[$key] ?? []);
		}
		$this->pending = $this->owners = [];
	}
}
