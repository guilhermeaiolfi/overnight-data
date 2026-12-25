<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation;

use function array_key_exists;
use function count;
use function implode;
use InvalidArgumentException;
use function is_array;
use function is_object;
use function json_encode;
use const JSON_THROW_ON_ERROR;
use ON\Data\Key;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Representation\Sync\RepresentationReader;
use ON\Data\ORM\Write\EntityRef;
use ON\Data\ORM\Write\WriteIntent;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\Result\FetchedRow;
use ON\Data\Query\SelectQuery;
use function ON\Data\Record\extractKeyTuple;
use ON\Data\Record\ReadBatch;
use ON\Data\Record\Record;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\RepresentationSource;
use RuntimeException;
use function spl_object_id;
use function sprintf;

/** Bind fetched records or externally supplied identities to mapped baselines. */
final readonly class WritableProjectionHydrator
{
	public function __construct(private Session $session, private readonly ConversionGateway $gateway)
	{
	}

	/**
	 * @param list<FetchedRow> $rows
	 * @param list<object> $objects
	 */
	public function track(
		SelectQuery $query,
		RepresentationSchema $schema,
		array $rows,
		array $objects,
		array $observations,
	): void {
		if (count($rows) !== count($objects)) {
			throw new RuntimeException('Expected one fetched row per object.');
		}
		$batch = new ReadBatch($this->session->records());
		foreach ($rows as $row) {
			$this->collectSources($batch, $schema, $row);
		}
		foreach ($observations as $observation) {
			$this->session->bindCollection($observation['collection']);
			$batch->observe($observation);
		}
		$batch->publish();
		unset($batch);

		$coverage = [];
		$this->collectCoverage($query, $schema, $coverage);
		foreach ($objects as $index => $object) {
			$row = $rows[$index] ?? throw new RuntimeException("Missing fetched row for object at index {$index}.");
			$this->hydrateObject($object, $schema, $row, $coverage);
		}
	}

	/** Collect from the executed selection, even when mapping omits a child property. */
	private function collectSources(ReadBatch $batch, RepresentationSchema $schema, FetchedRow $row): void
	{
		foreach ($schema->getSources() as $source) {
			$fields = $row->sources[$source->getPathKey()] ?? [];
			$collection = $source->getCollection();
			if ($collection->hasPrimaryKey() && extractKeyTuple($collection->getPrimaryKey(), $fields) !== null) {
				$batch->add($this->session->bindCollection($collection), $fields);

				continue;
			}

			$required = ! $source->isFlat();
			foreach ($source->getFields() as $field) {
				if (! $field->shouldSkipWhenMissing() || isset($fields[$field->getFieldName()])) {
					$required = true;

					break;
				}
			}
			if ($required) {
				throw new RuntimeException("Writable result for '{$collection->getName()}' is missing primary key identity.");
			}
		}
		foreach ($row->relations as $path => $children) {
			if ($children === null || $children === []) {
				continue;
			}
			$childSchema = $schema->getRelation($path)->getRelatedSchema();
			if ($children instanceof FetchedRow) {
				$this->collectSources($batch, $childSchema, $children);
			} else {
				foreach ($children as $child) {
					$this->collectSources($batch, $childSchema, $child);
				}
			}
		}
	}

	/** @param array<int, RelationCoverage> $coverage Per-execution evidence for each projected relation. */
	private function collectCoverage(SelectQuery|RelationRef $level, RepresentationSchema $schema, array &$coverage): void
	{
		foreach ($schema->getRelations() as $relation) {
			$ref = $level->findRelationRef($relation->getPath());
			if ($ref === null || ! $relation->hasFixedSchema()) {
				continue;
			}
			$coverage[spl_object_id($relation)] = $ref->getLoadKnowledge();
			$this->collectCoverage($ref, $relation->getRelatedSchema(), $coverage);
		}
	}

	/**
	 * Adoção externa (spec v0.3 §2.2):
	 * - Vincula apenas por identidade (RecordStore::identify), SEM importar atributos externos como confirmados;
	 * - Rejeita divergência entre $rootKey explícita e PK presente no DTO antes de qualquer mutação;
	 * - Repetir adopt() no mesmo objeto já rastreado preserva edições pendentes e flag ignored (rejeitando troca de PK).
	 */
	public function adopt(
		object $representation,
		RepresentationSchema $schema,
		?Key $rootKey = null,
	): void {
		$this->session->records()->atomic(fn () => $this->session->representations->atomicRead(
			function () use ($representation, $schema, $rootKey): void {
				$this->hydrateObject($representation, $schema, explicitRootKey: $rootKey);
			},
		));
	}

	/**
	 * @param array<int, RelationCoverage>|null $loads Absent for external adoption.
	 */
	private function hydrateObject(
		object $representation,
		RepresentationSchema $schema,
		?FetchedRow $row = null,
		?array $loads = null,
		?Key $explicitRootKey = null,
		?RepresentationSource $occurrenceSource = null,
	): TrackedRepresentation {
		if ($loads !== null && $row === null) {
			throw new RuntimeException("Missing fetched row for '{$schema->getCollectionName()}'.");
		}
		$existing = $this->session->representations->trackedOf($representation);
		$properties = (new RepresentationReader($this->gateway))->projectionValues($representation, $schema);

		if ($existing !== null && $row === null) {
			$root = $schema->getSource($schema->getRepresentedPath());
			if ($root !== null) {
				$identity = $this->adoptedRootKey($root, $properties, $explicitRootKey);
				if ($existing->rootRecord()->hasKey() && $existing->rootRecord()->key()->getValues() !== $identity) {
					throw new InvalidArgumentException(sprintf(
						"Cannot re-adopt '%s' with conflicting identity %s (already tracked as %s).",
						$schema->getCollectionName(),
						json_encode($identity, JSON_THROW_ON_ERROR),
						json_encode($existing->rootRecord()->key()->getValues(), JSON_THROW_ON_ERROR),
					));
				}
			}

			return $existing;
		}

		$recordsBySourceKey = $baselines = $valuesByRecord = [];
		$sources = $schema->getSources();
		foreach ($sources as $source) {
			$key = $source->getPathKey();
			$fields = $row?->sources[$key] ?? [];
			$record = $row !== null
				? $this->bindFetched($source, $fields)
				: $this->bindAdopted($source, $properties, $explicitRootKey);
			// Reusing a mapped object must never substitute its old identity for a fetched one.
			if ($existing !== null && $existing->recordForSourceKey($key) !== $record) {
				throw new RuntimeException("A tracked object cannot represent different fetched sources for '{$schema->getCollectionName()}'.");
			}
			if ($record === null) {
				continue;
			}
			$recordsBySourceKey[$key] = $record;

			foreach ($source->getFields() as $field) {
				$path = $field->getPath();
				if ($field->isPublic() && array_key_exists($path, $properties)) {
					$baselines[$path] = $properties[$path];
				}
				if ($row === null && array_key_exists($path, $properties)) {
					$this->checkAlias($valuesByRecord, $record, $field, $properties[$path]);
				}
			}
		}

		if (! isset($recordsBySourceKey[$schema->getRepresentedSourceKey()])) {
			throw new RuntimeException("Writable result for '{$schema->getCollectionName()}' has no root source identity.");
		}

		if ($existing !== null) {
			return $existing;
		}

		$tracked = new TrackedRepresentation(
			schema: $schema,
			recordsBySourceKey: $recordsBySourceKey,
			fieldBaseline: $baselines,
			occurrence: $occurrenceSource !== null ? ($recordsBySourceKey[$occurrenceSource->getPathKey()] ?? null) : null,
		);
		$this->session->representations->attach($representation, $tracked);

		foreach ($schema->getRelations() as $relSchema) {
			$relPath = $relSchema->getPath();
			$relName = $relSchema->getRelationName();

			if (! $relSchema->isVisible() || ! array_key_exists($relPath, $properties)) {
				continue;
			}

			$children = $row?->relations[$relPath] ?? null;
			$childSchema = $relSchema->getRelatedSchema();
			$childOccurrenceSource = $row !== null ? $relSchema->getOccurrenceSource() : null;
			$coverage = $loads[spl_object_id($relSchema)] ?? RelationCoverage::Unknown;

			if ($relSchema->isMany()) {
				$items = is_array($properties[$relPath]) ? $properties[$relPath] : [];
				$childRecords = [];
				$memberClass = null;
				$byObject = [];
				foreach ($children ?? [] as $child) {
					if ($child->object === null || isset($byObject[spl_object_id($child->object)])) {
						throw new RuntimeException("Writable relation '{$relPath}' needs distinct objects for different fetched sources.");
					}
					$byObject[spl_object_id($child->object)] = $child;
				}
				if ($row !== null && count($items) !== count($byObject)) {
					throw new RuntimeException("Writable relation '{$relPath}' must retain all mapped items.");
				}
				foreach ($items as $item) {
					if (! is_object($item)) {
						if ($row !== null) {
							throw new RuntimeException("Writable relation '{$relPath}' requires mapped objects.");
						}

						continue;
					}
					$id = spl_object_id($item);
					$childRow = $byObject[$id] ?? null;
					unset($byObject[$id]);
					if ($row !== null && $childRow === null) {
						throw new RuntimeException("Writable relation '{$relPath}' must retain each mapped object exactly once.");
					}
					if ($row === null && $this->shouldDeferUnidentifiedChild($item, $childSchema)) {
						continue;
					}
					$memberClass ??= $item::class;
					$child = $this->hydrateObject($item, $childSchema, $childRow, $loads, occurrenceSource: $childOccurrenceSource);
					$childRecords[] = $child->rootRecord();
				}
				if ($coverage === RelationCoverage::Unknown && $childRecords !== []) {
					$coverage = RelationCoverage::Partial;
				}
				$tracked->setRelationBaseline(
					$relPath,
					$coverage,
					$childRecords,
					singular: false,
					filtered: $coverage === RelationCoverage::Partial,
					relationName: $relName,
					memberClass: $memberClass,
					occurrences: $childOccurrenceSource === null ? [] : $this->session->representations->occurrencesOf($items),
				);

				continue;
			}

			$targetObj = $properties[$relPath];
			if ($row !== null && ($targetObj !== $children?->object || ($children !== null && $targetObj === null))) {
				throw new RuntimeException("Writable relation '{$relPath}' must retain its mapped object.");
			}
			$deferredSingular = $row === null && is_object($targetObj)
				&& $this->shouldDeferUnidentifiedChild($targetObj, $childSchema);
			$targetRec = (is_object($targetObj) && ! $deferredSingular)
				? $this->hydrateObject($targetObj, $childSchema, $children, $loads, occurrenceSource: $childOccurrenceSource)->rootRecord()
				: null;
			if ($targetRec !== null && $coverage === RelationCoverage::Unknown) {
				$coverage = RelationCoverage::Full;
			}
			$tracked->setRelationBaseline(
				$relPath,
				$coverage,
				$targetRec !== null ? [$targetRec] : [],
				singular: true,
				filtered: $coverage === RelationCoverage::Partial,
				relationName: $relName,
				memberClass: $targetRec !== null ? $targetObj::class : null,
			);
		}

		return $tracked;
	}

	/** Different structural sources can identify the same record, including through shared fields. */
	private function checkAlias(array &$seen, Record $record, FieldNode $field, mixed $value): void
	{
		$id = spl_object_id($record);
		$name = $field->getFieldName();
		$key = $record->collection->getFieldAliases()[$name][0] ?? $name;
		$previous = $seen[$id][$key] ?? null;
		if ($previous !== null && $previous['value'] !== $value
			&& ! (is_object($previous['value']) && is_object($value) && $previous['value'] == $value)) {
			throw new RuntimeException(sprintf(
				"Projection aliases '%s' and '%s' disagree on field '%s' of '%s'.",
				$previous['path'],
				$field->getPath(),
				$name,
				$record->collection->getName(),
			));
		}
		$seen[$id][$key] = ['path' => $field->getPath(), 'value' => $value];
	}

	/** @param array<string, mixed> $fields */
	private function bindFetched(RepresentationSource $source, array $fields): ?Record
	{
		$collection = $source->getCollection();
		$key = $collection->hasPrimaryKey() ? $collection->getPrimaryKey() : [];
		$tuple = $key === [] ? null : extractKeyTuple($key, $fields);

		return $tuple === null ? null : $this->session->records()->findUnique($collection, $key, $tuple);
	}

	/** @param array<string, mixed> $properties */
	private function bindAdopted(RepresentationSource $source, array $properties, ?Key $explicitRootKey): ?Record
	{
		$key = $source->isRepresented()
			? $this->adoptedRootKey($source, $properties, $explicitRootKey)
			: $this->adoptedKey($source, $properties);
		if ($key === null) {
			foreach ($source->getFields() as $field) {
				if (! $field->shouldSkipWhenMissing() || isset($properties[$field->getPath()])) {
					throw new RuntimeException("Writable related source '{$source->getCollection()->getName()}' is missing primary key identity.");
				}
			}

			return null;
		}

		$collection = $this->session->bindCollection($source->getCollection());

		return $this->session->records()->identify($collection->getKeyFromRecord($key));
	}

	/** @param array<string, mixed> $visible */
	private function adoptedRootKey(RepresentationSource $source, array $visible, ?Key $explicitRootKey): array
	{
		$collectionName = $source->getCollection()->getName();
		if ($explicitRootKey !== null) {
			// Check each alias independently so a missing or matching alias cannot hide a conflict.
			foreach ($source->getFields() as $field) {
				$path = $field->getPath();
				if (! isset($visible[$path])) {
					continue;
				}

				$conflict = $explicitRootKey->conflictingIdentityField([$field->getFieldName() => $visible[$path]]);
				if ($conflict !== null) {
					throw new InvalidArgumentException(sprintf(
						"Conflicting identity on adopt('%s'): DTO path '%s' disagrees with explicit key field '%s'.",
						$collectionName,
						$path,
						$conflict,
					));
				}
			}

			return $explicitRootKey->getValues();
		}

		$extracted = $this->adoptedKey($source, $visible);
		if ($extracted === null) {
			throw new RuntimeException(sprintf(
				"Writable result for '%s' is missing primary key identity (%s).",
				$collectionName,
				implode(', ', $source->getCollection()->getPrimaryKey()),
			));
		}

		return $extracted;
	}

	/** @param array<string, mixed> $visible */
	private function adoptedKey(RepresentationSource $source, array $visible): ?array
	{
		$collection = $source->getCollection();
		if (! $collection->hasPrimaryKey()) {
			return null;
		}
		$paths = $source->getPrimaryKeyPaths();
		$key = [];
		foreach ($collection->getPrimaryKey() as $index => $name) {
			$path = $paths[$index];
			if ($path === null || ! isset($visible[$path])) {
				return null;
			}
			$key[$name] = $visible[$path];
		}

		return $key;
	}

	/**
	 * Em adopt(), filhos novos sem nenhuma coluna de PK preenchida ficam para descoberta tardia no flush().
	 * PK composta parcialmente preenchida é rejeitada imediatamente como chave ambígua/incompleta.
	 */
	private function shouldDeferUnidentifiedChild(object $child, RepresentationSchema $childSchema): bool
	{
		if ($this->session->representations->trackedOf($child) !== null) {
			return false;
		}
		if ($child instanceof Record || $child instanceof EntityRef || $child instanceof WriteIntent) {
			return true;
		}

		$rootSource = $childSchema->getSource($childSchema->getRepresentedPath());
		if ($rootSource === null) {
			return false;
		}

		$colDef = $rootSource->getCollection();
		if (! $colDef->hasPrimaryKey()) {
			return false;
		}

		$visible = (new RepresentationReader($this->gateway))->projectionValues($child, $childSchema);
		$pkFields = $colDef->getPrimaryKey();
		$pkPaths = $rootSource->getPrimaryKeyPaths();

		$presentNonNull = 0;
		foreach ($pkFields as $idx => $fieldName) {
			$path = $pkPaths[$idx] ?? $fieldName;
			$val = array_key_exists($path, $visible) ? $visible[$path] : ($visible[$fieldName] ?? null);
			if ($val !== null) {
				++$presentNonNull;
			}
		}

		if ($presentNonNull === 0) {
			return true;
		}

		if ($presentNonNull < count($pkFields)) {
			throw new InvalidArgumentException(sprintf(
				"Ambiguous partial primary key on adopted related '%s' (%s).",
				$colDef->getName(),
				implode(', ', $pkFields),
			));
		}

		return false;
	}
}
