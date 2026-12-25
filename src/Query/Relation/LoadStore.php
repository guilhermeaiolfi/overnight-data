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
	public function __construct(private readonly Load $load)
	{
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
