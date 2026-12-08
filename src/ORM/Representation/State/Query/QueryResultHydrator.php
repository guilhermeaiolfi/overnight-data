<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\State\Query;

use Closure;
use InvalidArgumentException;
use ON\Data\Key;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Representation\Schema\Query\QueryRepresentationPlan;
use ON\Data\ORM\Representation\State\CleanSourceBinder;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Representation\Sync\RepresentationReader;
use ON\Data\ORM\Representation\Sync\RepresentationSourceReader;
use ON\Data\ORM\SessionContext;
use ON\Data\Query\Result\WritablePreparation;
use ON\Data\Query\Result\WritableResultHandler;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationSchema;

final readonly class QueryResultHydrator implements WritableResultHandler
{
	/** @var Closure(): RepresentationReader */
	private Closure $newReader;

	/** @param (Closure(): RepresentationReader)|null $newReader */
	public function __construct(private SessionContext $session, ?Closure $newReader = null)
	{
		$this->newReader = $newReader ?? static fn (): RepresentationReader => new RepresentationReader();
	}

	public function prepare(SelectQuery $query): QueryRepresentationPlan
	{
		return new QueryRepresentationPlan($query->projection());
	}

	public function track(SelectQuery $query, WritablePreparation $preparation, array $rawRows, array $objects): void
	{
		if (! $preparation instanceof QueryRepresentationPlan) {
			throw new InvalidArgumentException(sprintf('QueryResultHydrator requires %s; %s was provided.', QueryRepresentationPlan::class, $preparation::class));
		}

		$schema = $preparation->getFetchSchema();
		$root = null;
		foreach ($schema->getSources() as $source) {
			if ($source->isRoot()) {
				$root = $source;

				break;
			}
		}

		$this->session->atomic(function () use ($schema, $root, $rawRows, $objects): void {
			$reader = ($this->newReader)();
			foreach ($objects as $index => $object) {
				$row = $rawRows[$index] ?? [];
				$key = $root === null ? null : RepresentationSourceReader::keyFromRow($root, $row);
				if ($key === null) {
					throw StateException::writableResultMissingIdentity($schema->getCollectionName(), $schema->getCollection()->getPrimaryKey());
				}
				$visited = [];
				$this->hydrateObject($object, $schema, $row, $reader, $visited, $key);
			}
		});
	}

	/** @param array<string, mixed> $sourceRow */
	public function hydrate(
		object $representation,
		RepresentationSchema $schema,
		array $sourceRow,
		?Key $rootKey = null,
	): RepresentationState {
		return $this->session->atomic(function () use ($representation, $schema, $sourceRow, $rootKey): RepresentationState {
			$visited = [];

			return $this->hydrateObject($representation, $schema, $sourceRow, ($this->newReader)(), $visited, $rootKey);
		});
	}

	/**
	 * @param array<string, mixed> $sourceRow
	 * @param array<int, true> $visited
	 */
	private function hydrateObject(
		object $representation,
		RepresentationSchema $schema,
		array $sourceRow,
		RepresentationReader $reader,
		array &$visited,
		?Key $rootKey = null,
	): RepresentationState {
		$state = $this->session->getRepresentations()->get($representation);
		if ($state === null) {
			$state = $this->bind($representation, $reader, $schema, $sourceRow, $rootKey);
			$this->session->attachRepresentation($representation, $state);
		}

		$id = spl_object_id($representation);
		if (isset($visited[$id])) {
			return $state;
		}
		$visited[$id] = true;

		$relations = $this->session->getRelations();
		foreach ($state->getSchema()->getRelations() as $relation) {
			$owner = $state->requireRootRecord();
			$name = $relation->getRelationName();
			$childSchema = $relation->getRelatedSchema();
			$rawChildren = $sourceRow[$relation->getPath()] ?? null;

			if ($relation->isMany()) {
				$items = $reader->readItems($representation, $relation, $this->relationError(...));
				$childRecords = [];
				foreach ($items as $index => $item) {
					$childRow = is_array($rawChildren) ? ($rawChildren[$index] ?? null) : null;
					$childRecords[] = $this->hydrateObject($item, $childSchema, $this->childRow($childRow), $reader, $visited)->requireRootRecord();
				}

				$knowledge = $relation->getLoadKnowledge();
				if ($knowledge === RelationLoadKnowledge::Unknown && $childRecords !== []) {
					$knowledge = RelationLoadKnowledge::Partial;
				}
				$relations->getOrCreateMany($owner, $name)->mergeBaseline($childRecords, $knowledge);

				continue;
			}

			$target = $reader->readTarget($representation, $relation, $this->relationError(...));
			$targetRecord = $target === null
				? null
				: $this->hydrateObject($target, $childSchema, $this->childRow($rawChildren), $reader, $visited)->requireRootRecord();

			$known = $targetRecord !== null || $relation->getLoadKnowledge() !== RelationLoadKnowledge::Partial;
			$relations->getOrCreateOne($owner, $name)->mergeBaseline($targetRecord, $known);
		}

		return $state;
	}

	/** @param array<string, mixed> $sourceRow */
	private function bind(
		object $representation,
		RepresentationReader $reader,
		RepresentationSchema $schema,
		array $sourceRow,
		?Key $rootKey,
	): RepresentationState {
		$paths = [];
		foreach ($schema->getFields() as $field) {
			$paths[] = $field->getPath();
		}
		$visible = $paths === [] ? [] : $reader->readFields($representation, $paths);
		$baselines = [];
		$loadedValues = [];
		foreach ($paths as $path) {
			$hasVisible = array_key_exists($path, $visible);
			$hasRow = array_key_exists($path, $sourceRow);
			// The shared record can already contain a pending edit. A new object starts from what it sees.
			if ($hasVisible) {
				$baselines[$path] = $visible[$path];
			} elseif ($hasRow) {
				$baselines[$path] = $sourceRow[$path];
			}

			if ($hasRow) {
				$loadedValues[$path] = $sourceRow[$path];
			} elseif ($hasVisible) {
				$loadedValues[$path] = $visible[$path];
			}
		}

		$bound = CleanSourceBinder::bind(
			$this->session->getRecords(),
			$schema,
			$loadedValues,
			$rootKey,
			static fn (Key $key): string => sprintf(
				"Cannot hydrate writable query result for collection '%s' because key '%s' is already tracked as removed.",
				$key->getCollection()->getName(),
				$key->getDebugString(),
			),
		);

		return RepresentationState::fromRecords($schema, $bound, $baselines);
	}

	/** @return array<string, mixed> */
	private function childRow(mixed $value): array
	{
		/** @var array<string, mixed> $row */
		$row = is_array($value) ? $value : [];

		return $row;
	}

	private function relationError(string $message): StateException
	{
		return new StateException(rtrim($message, '.') . ' during query hydration.');
	}
}
