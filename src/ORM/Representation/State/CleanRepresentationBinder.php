<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\State;

use ON\Data\Key;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Representation\Sync\PathReadResult;
use ON\Data\ORM\Representation\Sync\RepresentationSourceReader;
use ON\Data\ORM\SessionContext;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationSchema;
use SplObjectStorage;

/** @internal Stage clean bindings until the operation has validated every representation. */
final class CleanRepresentationBinder
{
	private RecordStateStore $records;
	/** @var SplObjectStorage<object, RepresentationState> */
	private SplObjectStorage $representations;
	/** @var array<string, array{record: RecordState, values: array<string, mixed>}> */
	private array $pendingCleanValues = [];
	/** @var list<array{type: 'many', owner: RecordState, name: string, schema: RepresentationSchema, items: list<RecordState>, knowledge: RelationLoadKnowledge}|array{type: 'one', owner: RecordState, name: string, schema: RepresentationSchema, target: RecordState|null, known: bool}> */
	private array $stagedRelations = [];

	public function __construct(private readonly SessionContext $session)
	{
		$this->records = new RecordStateStore();
		$this->representations = new SplObjectStorage();
	}

	public function getRepresentation(object $representation): ?RepresentationState
	{
		return $this->representations[$representation] ?? $this->session->getRepresentations()->get($representation);
	}

	public function stageRepresentation(object $representation, RepresentationState $state): void
	{
		foreach ($state->getUniqueRecords() as $record) {
			$this->records->add($record);
		}
		$this->representations[$representation] = $state;
	}

	/**
	 * @param list<RecordState> $items
	 */
	public function stageManyRelation(
		RecordState $owner,
		string $name,
		RepresentationSchema $childSchema,
		array $items,
		RelationLoadKnowledge $knowledge,
	): void {
		$this->stagedRelations[] = [
			'type' => 'many',
			'owner' => $owner,
			'name' => $name,
			'schema' => $childSchema,
			'items' => $items,
			'knowledge' => $knowledge,
		];
	}

	public function stageOneRelation(
		RecordState $owner,
		string $name,
		RepresentationSchema $childSchema,
		?RecordState $target,
		bool $known,
	): void {
		$this->stagedRelations[] = [
			'type' => 'one',
			'owner' => $owner,
			'name' => $name,
			'schema' => $childSchema,
			'target' => $target,
			'known' => $known,
		];
	}

	public function commit(): void
	{
		foreach ($this->representations as $representation) {
			$this->session->attachRepresentation($representation, $this->representations[$representation]);
		}

		foreach ($this->pendingCleanValues as ['record' => $record, 'values' => $values]) {
			$record->mergeCleanValues($values);
		}

		$relations = $this->session->getRelations();
		foreach ($this->stagedRelations as $entry) {
			$existing = $relations->get($entry['owner'], $entry['name']);
			if ($entry['type'] === 'many') {
				if ($existing instanceof ToManyRelationState) {
					$existing->mergeLoadedBaseline($entry['items'], $entry['knowledge']);

					continue;
				}

				if ($existing !== null) {
					throw new StateException(sprintf(
						"Relation '%s' is already tracked with incompatible cardinality.",
						$entry['name'],
					));
				}

				$relations->add(match ($entry['knowledge']) {
					RelationLoadKnowledge::Full => ToManyRelationState::full($entry['owner'], $entry['name'], $entry['schema'], $entry['items']),
					RelationLoadKnowledge::Partial => ToManyRelationState::partial($entry['owner'], $entry['name'], $entry['schema'], $entry['items']),
					RelationLoadKnowledge::Unknown => new ToManyRelationState($entry['owner'], $entry['name'], $entry['schema'], $entry['items']),
				});

				continue;
			}

			if ($existing instanceof ToOneRelationState) {
				$existing->mergeLoadedBaseline($entry['target'], $entry['known']);

				continue;
			}

			if ($existing !== null) {
				throw new StateException(sprintf(
					"Relation '%s' is already tracked with incompatible cardinality.",
					$entry['name'],
				));
			}

			$relations->add(new ToOneRelationState(
				$entry['owner'],
				$entry['name'],
				$entry['schema'],
				$entry['target'],
				$entry['known'],
			));
		}
	}

	/**
	 * @param callable(string): PathReadResult<mixed> $read
	 * @return array<string, RecordState>
	 */
	public function bind(RepresentationSchema $schema, callable $read, ?Key $rootKey): array
	{
		$sources = $schema->getSources();
		if ($sources === [] && $schema->getRelations() !== []) {
			$key = $rootKey ?? throw StateException::writableResultMissingIdentity($schema->getCollectionName(), $schema->getCollection()->getPrimaryKey());

			return ['' => $this->bindClean($key, $key->getValues())];
		}

		$keys = [];
		$valuesByKey = [];
		foreach ($sources as $source) {
			[$reads, $values] = RepresentationSourceReader::read($source, $read);
			$key = RepresentationSourceReader::resolveKey($source, $reads, $source->isRoot() ? $rootKey : null)
				?? throw StateException::writableResultMissingIdentity($source->getCollection()->getName(), $source->getCollection()->getPrimaryKey());
			$keys[$source->getPathKey()] = $key;
			$hash = $key->getHash();
			if (isset($valuesByKey[$hash])) {
				foreach (array_intersect_key($values, $valuesByKey[$hash]) as $field => $value) {
					if ($value !== $valuesByKey[$hash][$field]) {
						throw new StateException(sprintf(
							"Sources for collection '%s' with key '%s' disagree on field '%s'.",
							$source->getCollection()->getName(),
							$key->getDebugString(),
							$field,
						));
					}
				}
				$valuesByKey[$hash] += $values;
			} else {
				$valuesByKey[$hash] = $values;
			}
		}

		// A self-join can expose the same row through several paths, each with different fields.
		$bound = [];
		$byKey = [];
		foreach ($keys as $path => $key) {
			$hash = $key->getHash();
			$bound[$path] = $byKey[$hash] ??= $this->bindClean($key, $valuesByKey[$hash]);
		}

		return $bound;
	}

	/** @param array<string, mixed> $values */
	private function bindClean(Key $key, array $values): RecordState
	{
		$existing = $this->records->getByKey($key) ?? $this->session->getRecords()->getActive($key, sprintf(
			"Cannot build projection representation for collection '%s' because key '%s' is already tracked as removed.",
			$key->getCollection()->getName(),
			$key->getDebugString(),
		));
		if ($existing instanceof RecordState) {
			$hash = $existing->getStateHash();
			$pending = $this->pendingCleanValues[$hash]['values'] ?? [];
			$this->pendingCleanValues[$hash] = [
				'record' => $existing,
				'values' => $pending + $values,
			];

			return $existing;
		}

		return RecordState::clean($key, $values);
	}
}
