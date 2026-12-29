<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\SourceMap;
use ON\Data\Record\Record;
use ON\Data\Record\RelationCoverage;

/**
 * Extension contract passed to {@see LoaderInterface} implementations.
 *
 * Exposes only domain intent for planning sources, supplying rows, reporting
 * coverage, and navigating parent/chained levels — never internal branch
 * lifecycle, storage, or projection-mapping mechanics.
 */
final readonly class Load
{
	/** @internal */
	public function __construct(private RelationLoadBranch $branch)
	{
	}

	public function getSelection(): RelationRef
	{
		return $this->branch->getSelection();
	}

	/** Only the first loader applies the public selection's filters, ordering and strategy. */
	public function getSelectionOptions(): ?RelationRef
	{
		return $this->branch->getSelectionOptions();
	}

	public function getRelation(): RelationInterface
	{
		return $this->branch->getRelation();
	}

	public function getCollection(): CollectionInterface
	{
		return $this->branch->getCollection();
	}

	public function getKeys(): RelationKeyPairing
	{
		return $this->branch->getKeys();
	}

	public function getLabel(): string
	{
		return $this->branch->getLabel();
	}

	public function returnsMany(): bool
	{
		return $this->branch->returnsMany();
	}

	public function getParent(): LoadParent
	{
		return $this->branch->getParent()->asParent();
	}

	public function getNext(): ?self
	{
		return $this->branch->getNext()?->getLoad();
	}

	public function getResult(): self
	{
		return $this->branch->getResult()->getLoad();
	}

	/** @return list<string> */
	public function getDeferredPaths(): array
	{
		return $this->branch->getDeferredPaths();
	}

	/** @return list<int|string|array<string, scalar>> */
	public function getReferences(): array
	{
		return $this->branch->getReferences();
	}

	/** Resolve once per distinct discriminator tuple, retaining canonical PHP types. */
	public function resolve(Record $owner): ?RelationSchema
	{
		return $this->branch->resolve($owner);
	}

	/** Let descendants share this query or join and include their required columns. */
	public function bindSource(QuerySourceInterface $source): void
	{
		$this->branch->bindSource($source);
	}

	public function hasSource(): bool
	{
		return $this->branch->hasSource();
	}

	public function getSource(): QuerySourceInterface
	{
		return $this->branch->getSource();
	}

	public function getQuery(): SelectQuery
	{
		return $this->branch->getQuery();
	}

	public function getQueryRelation(): RelationRef
	{
		return $this->branch->getQueryRelation();
	}

	public function getSourceMap(): SourceMap
	{
		return $this->branch->getSourceMap();
	}

	public function isJoinedAttachment(): bool
	{
		return $this->branch->isJoinedAttachment();
	}

	/**
	 * Record own-level fields required for identity or join correlation.
	 *
	 * @param list<string> $fieldNames
	 * @return list<string>
	 */
	public function requireFields(array $fieldNames): array
	{
		return $this->branch->requireFields($fieldNames);
	}

	/** @return list<string> */
	public function getRequiredFieldNames(): array
	{
		return $this->branch->getRequiredFieldNames();
	}

	/**
	 * Logical fields and their SQL aliases, excluding projection-only values.
	 *
	 * @return array<string, string>
	 */
	public function getColumns(): array
	{
		return $this->branch->getColumns();
	}

	/** Allocate a loader expression without adding it to any record. */
	public function allocateColumn(SelectQuery $query, ValueExpressionInterface $expression): string
	{
		return $this->branch->allocateColumn($query, $expression);
	}

	public function setRows(iterable $rows): void
	{
		$this->branch->setRows($rows);
	}

	/** @param iterable<iterable> $batches */
	public function setBatches(iterable $batches): void
	{
		$this->branch->setBatches($batches);
	}

	public function getRows(): iterable
	{
		return $this->branch->getRows();
	}

	/** Extract declared logical fields. Keep expressions local to the projection. */
	public function extract(array $row): ?array
	{
		return $this->branch->extract($row);
	}

	/** @param array<string, mixed> $fields */
	public function put(array $fields, ?Record $owner = null): Record
	{
		return $this->branch->put($fields, $owner);
	}

	/** Receive one mapped SQL row, including expressions and writable flat keys. */
	public function putRow(array $row, ?Record $owner = null): ?Record
	{
		return $this->branch->putRow($row, $owner);
	}

	/** A deferred target has already assembled its own read-only projection. */
	public function putTarget(Record $owner, CollectionInterface $target, array $fields, array $projection): void
	{
		$this->branch->putTarget($owner, $target, $fields, $projection);
	}

	/** A loader may report a different result for each owner, including empty lists. */
	public function setCoverage(RelationCoverage $coverage, ?Record $owner = null): void
	{
		$this->branch->setCoverage($coverage, $owner);
	}

	public function observeSlices(RelationCoverage $coverage): void
	{
		$this->branch->observeSlices($coverage);
	}

	public function save(string $key, mixed $value): void
	{
		$this->branch->save($key, $value);
	}

	public function has(string $key): bool
	{
		return $this->branch->has($key);
	}

	public function get(string $key): mixed
	{
		return $this->branch->get($key);
	}
}
