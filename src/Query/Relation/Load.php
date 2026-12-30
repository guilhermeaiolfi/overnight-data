<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use Closure;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\SourceMap;
use ON\Data\Record\Record;
use ON\Data\Record\RelationCoverage;

/**
 * Execution-scoped extension contract passed to {@see LoaderInterface} implementations.
 *
 * Exposes only domain intent for planning sources, supplying rows, reporting
 * coverage, and navigating owners/chained levels — never internal branch
 * lifecycle, storage, or projection-mapping mechanics. Handles are closed when
 * execution ends and cannot be cloned.
 */
final class Load
{
	private ?RelationLoadBranch $branch;

	/** @var array<string, mixed> */
	private array $saved = [];

	/** @internal */
	public function __construct(RelationLoadBranch $branch, ?Closure &$close = null)
	{
		$this->branch = $branch;
		$close = function (): void {
			$this->branch = null;
			$this->saved = [];
		};
	}

	public function __clone(): never
	{
		throw new LogicException('Load handles cannot be cloned.');
	}

	public function getSelection(): RelationRef
	{
		return $this->branch()->getSelection();
	}

	/** Only the first loader applies the public selection's filters, ordering and strategy. */
	public function getSelectionOptions(): ?RelationRef
	{
		return $this->branch()->getSelectionOptions();
	}

	public function getRelation(): RelationInterface
	{
		return $this->branch()->getRelation();
	}

	public function getCollection(): CollectionInterface
	{
		return $this->branch()->getCollection();
	}

	public function getKeys(): RelationKeyPairing
	{
		return $this->branch()->getKeys();
	}

	public function getLabel(): string
	{
		return $this->branch()->getLabel();
	}

	public function returnsMany(): bool
	{
		return $this->branch()->returnsMany();
	}

	/** @return list<Record> */
	public function getOwners(): array
	{
		return $this->branch()->getParent()->getRecords();
	}

	/**
	 * Distinct non-null reference values from the owner records.
	 * Single-field lists yield scalars; composite lists yield associative maps.
	 *
	 * @param list<string>|null $fields Defaults to the pairing's left fields; explicit [] returns [].
	 * @return list<scalar|array<string, scalar>>
	 */
	public function getReferences(?array $fields = null): array
	{
		return $this->branch()->getReferences($fields);
	}

	/**
	 * Record logical fields required on the immediate parent for identity or correlation.
	 *
	 * @param list<string> $fieldNames
	 * @return list<string>
	 */
	public function requireOwnerFields(array $fieldNames): array
	{
		return $this->branch()->getParent()->requireFields($fieldNames);
	}

	/** Whether the immediate parent has a mapped SQL source that can be joined. */
	public function canJoin(): bool
	{
		$branch = $this->branch();

		return $branch->getFetchMapping()->isMapped($branch->getParent());
	}

	public function getNext(): ?self
	{
		return $this->branch()->getNext()?->getLoad();
	}

	public function getResult(): self
	{
		return $this->branch()->getResult()->getLoad();
	}

	/** @return list<string> */
	public function getDeferredPaths(): array
	{
		return $this->branch()->getDeferredPaths();
	}

	/** Resolve once per distinct discriminator tuple, retaining canonical PHP types. */
	public function resolve(Record $owner): ?RelationSchema
	{
		return $this->branch()->resolve($owner);
	}

	/** Let descendants share this query or join and include their required columns. */
	public function bindSource(QuerySourceInterface $source): void
	{
		$branch = $this->branch();
		$branch->getFetchMapping()->bind($branch, $source);
	}

	public function hasSource(): bool
	{
		$branch = $this->branch();

		return $branch->getFetchMapping()->isMapped($branch);
	}

	public function getSource(): QuerySourceInterface
	{
		$branch = $this->branch();

		return $branch->getFetchMapping()->getSource($branch);
	}

	public function getQuery(): SelectQuery
	{
		$branch = $this->branch();

		return $branch->getFetchMapping()->getQuery($branch);
	}

	public function getQueryRelation(): RelationRef
	{
		$branch = $this->branch();

		return $branch->getFetchMapping()->getQueryRelation($branch);
	}

	public function getSourceMap(): SourceMap
	{
		$branch = $this->branch();

		return $branch->getFetchMapping()->getSourceMap($branch);
	}

	/**
	 * Record own-level fields required for identity or join correlation.
	 *
	 * @param list<string> $fieldNames
	 * @return list<string>
	 */
	public function requireFields(array $fieldNames): array
	{
		return $this->branch()->requireFields($fieldNames);
	}

	/** @return list<string> */
	public function getRequiredFieldNames(): array
	{
		return $this->branch()->getRequiredFieldNames();
	}

	/**
	 * Logical fields and their SQL aliases, excluding projection-only values.
	 *
	 * @return array<string, string>
	 */
	public function getColumns(): array
	{
		$branch = $this->branch();

		return $branch->getFetchMapping()->getColumns($branch)->getFields();
	}

	/**
	 * Allocate a loader expression on this level's bound query without adding it to any record.
	 * Requires {@see bindSource()} to have been called during planning.
	 */
	public function allocateColumn(ValueExpressionInterface $expression): string
	{
		$branch = $this->branch();
		$mapping = $branch->getFetchMapping();

		return $mapping->allocateColumn($mapping->getQuery($branch), $expression);
	}

	public function setRows(iterable $rows): void
	{
		$this->branch()->setRows($rows);
	}

	/** @param iterable<iterable> $batches */
	public function setBatches(iterable $batches): void
	{
		$this->branch()->setBatches($batches);
	}

	public function getRows(): iterable
	{
		return $this->branch()->getRows();
	}

	/** Extract declared logical fields. Keep expressions local to the projection. */
	public function extract(array $row): ?array
	{
		$branch = $this->branch();

		return $branch->getFetchMapping()->extractRow($branch, $row)[0] ?? null;
	}

	/** @param array<string, mixed> $fields */
	public function put(array $fields, ?Record $owner = null): Record
	{
		return $this->branch()->put($fields, $owner);
	}

	/** Receive one mapped SQL row, including expressions and writable flat keys. */
	public function putRow(array $row, ?Record $owner = null): ?Record
	{
		return $this->branch()->putRow($row, $owner);
	}

	/** A deferred target has already assembled its own read-only projection. */
	public function putTarget(Record $owner, CollectionInterface $target, array $fields, array $projection): void
	{
		$this->branch()->putTarget($owner, $target, $fields, $projection);
	}

	/** A loader may report a different result for each owner, including empty lists. */
	public function setCoverage(RelationCoverage $coverage, ?Record $owner = null): void
	{
		$this->branch()->setCoverage($coverage, $owner);
	}

	public function observeSlices(RelationCoverage $coverage): void
	{
		$this->branch()->observeSlices($coverage);
	}

	public function save(string $key, mixed $value): void
	{
		$this->branch();
		$this->saved[$key] = $value;
	}

	public function has(string $key): bool
	{
		$this->branch();

		return array_key_exists($key, $this->saved);
	}

	public function get(string $key): mixed
	{
		$branch = $this->branch();

		return array_key_exists($key, $this->saved)
			? $this->saved[$key]
			: throw new LoadRuntimeException("Missing '{$key}' on {$branch->getLabel()}.");
	}

	private function branch(): RelationLoadBranch
	{
		return $this->branch ?? throw new LoadRuntimeException('Load handle is closed after execution.');
	}
}
