<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation;

use function array_key_exists;
use function count;
use function get_object_vars;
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
use ON\Data\Query\Result\WritableResultHandler;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\RepresentationSource;
use RuntimeException;
use function spl_object_id;
use function sprintf;

/**
 * Ponte enxuta entre SelectQuery::to()->writable($session) (WritableResultHandler)
 * e RecordStore + ProjectionTracker da Session.
 *
 * Responsabilidades:
 * - prepare(): compila o RepresentationSchema real via $query->projection();
 * - track(): hidrata 1..N objetos vindos do banco (ingere valores confirmados no RecordStore);
 * - adopt(): vincula objeto externo por identidade (NUNCA ingere atributos externos como confirmados
 *   no RecordStore; baseline vive no próprio DTO; idempotente em re-adoção; rejeita divergência de PK).
 */
final readonly class WritableProjectionHydrator implements WritableResultHandler
{
	public function __construct(private Session $session, private readonly ConversionGateway $gateway)
	{
	}

	public function prepare(SelectQuery $query): RepresentationSchema
	{
		return $query->projection();
	}

	/**
	 * @param list<array<string, mixed>> $rawRows
	 * @param list<object> $objects
	 */
	public function track(
		SelectQuery $query,
		RepresentationSchema $schema,
		array $rawRows,
		array $objects,
	): void {
		$coverage = [];
		$this->collectCoverage($query, $schema, $coverage);
		foreach ($objects as $index => $object) {
			$row = $rawRows[$index] ?? [];
			$visited = [];
			$this->hydrateObject($object, $schema, $row, $visited, null, $coverage);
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
				$visited = [];
				$this->hydrateObject($representation, $schema, [], $visited, $rootKey, null);
			},
		));
	}

	/**
	 * @param array<string, mixed> $sourceRow
	 * @param array<int, true> $visited
	 * @param array<int, RelationCoverage>|null $loads Absent for external adoption.
	 */
	private function hydrateObject(
		object $representation,
		RepresentationSchema $schema,
		array $sourceRow,
		array &$visited,
		?Key $explicitRootKey,
		?array $loads,
		?RepresentationSource $occurrenceSource = null,
	): TrackedRepresentation {
		$confirmedFromStorage = $loads !== null;
		$oid = spl_object_id($representation);
		$existing = $this->session->representations->trackedOf($representation);
		$visible = get_object_vars($representation);
		$scalars = (new RepresentationReader($this->gateway))->projectionValues($representation, $schema);

		// Re-adoção / re-visita no mesmo objeto já rastreado: nunca apaga edições nem troca identidade silenciosamente!
		if ($existing !== null) {
			if (! $confirmedFromStorage) {
				$rootSource = $this->findRootSource($schema);
				if ($rootSource !== null) {
					$resolvedRootPk = $this->resolveRootPrimaryKey($rootSource, $sourceRow, $scalars, $explicitRootKey, $schema->getCollectionName());
					if ($existing->rootRecord()->hasKey() && $existing->rootRecord()->key()->getValues() !== $resolvedRootPk) {
						throw new InvalidArgumentException(sprintf(
							"Cannot re-adopt '%s' with conflicting identity %s (already tracked as %s).",
							$schema->getCollectionName(),
							json_encode($resolvedRootPk, JSON_THROW_ON_ERROR),
							json_encode($existing->rootRecord()->key()->getValues(), JSON_THROW_ON_ERROR),
						));
					}
				}
			}
			$visited[$oid] = true;

			return $existing;
		}

		if (isset($visited[$oid])) {
			throw new RuntimeException('Cyclic hydration detected before attachment.');
		}
		$visited[$oid] = true;

		// Valida TODAS as identidades (em especial rootKey explícita vs PK no DTO) ANTES de mutar o RecordStore!
		/** @var list<array{source: RepresentationSource, pkMap: array<string, mixed>}> $resolvedSources */
		$resolvedSources = [];
		$hasRoot = false;

		foreach ($schema->getSources() as $source) {
			if ($source->isRoot()) {
				$pkMap = $this->resolveRootPrimaryKey($source, $sourceRow, $scalars, $explicitRootKey, $schema->getCollectionName());
				$resolvedSources[] = ['source' => $source, 'pkMap' => $pkMap];
				$hasRoot = true;

				continue;
			}

			$pkMap = $this->extractSourcePrimaryKey($source, $sourceRow, $scalars);
			if ($pkMap === null) {
				if (! $this->canSkipUnidentifiedSource($source, $sourceRow, $scalars)) {
					throw new RuntimeException(sprintf(
						"Writable related source '%s' on '%s' is missing primary key identity.",
						$source->getCollection()->getName(),
						$schema->getCollectionName(),
					));
				}

				continue;
			}
			$resolvedSources[] = ['source' => $source, 'pkMap' => $pkMap];
		}

		if (! $hasRoot) {
			throw new RuntimeException(sprintf(
				"Writable result for '%s' has no root source identity.",
				$schema->getCollectionName(),
			));
		}

		/** @var array<string|int, Record> $recordsBySourceKey */
		$recordsBySourceKey = [];
		/** @var array<string, mixed> $baselines */
		$baselines = [];

		// Compare only values supplied by aliases in this representation, after resolving their canonical Record.
		/** @var array<int, array<string, array{path: string, value: mixed}>> $valuesByRecord */
		$valuesByRecord = [];
		foreach ($resolvedSources as ['source' => $source, 'pkMap' => $pkMap]) {
			$colDef = $this->session->bindCollection($source->getCollection());
			$loadedFields = $pkMap;
			$fieldValues = [];
			foreach ($source->getFields() as $field) {
				$path = $field->getPath();
				$inRow = array_key_exists($path, $sourceRow);
				$inObject = array_key_exists($path, $scalars);
				if (! $inRow && ! $inObject) {
					continue;
				}

				$baselines[$path] = $inObject ? $scalars[$path] : $sourceRow[$path];
				$value = $inRow ? $sourceRow[$path] : $scalars[$path];
				$column = $field->getFieldName();
				if ($confirmedFromStorage) {
					$loadedFields[$field->getFieldName()] = $value;
				}
				$fieldValues[] = [$column, $field->getFieldName(), $path, $value];
			}

			// Adoption binds identity without importing any values from the external DTO.
			$record = $confirmedFromStorage
				? $this->session->records()->ingest($colDef, $loadedFields)
				: $this->session->records()->identify($colDef->getKeyFromRecord($pkMap));
			$recordsBySourceKey[$source->getPathKey()] = $record;

			$recordId = spl_object_id($record);
			foreach ($fieldValues as [$column, $fieldName, $path, $value]) {
				$previous = $valuesByRecord[$recordId][$column] ?? null;
				if ($previous !== null && $previous['value'] !== $value
					&& ! (is_object($previous['value']) && is_object($value) && $previous['value'] == $value)) {
					throw new RuntimeException(sprintf(
						"Projection aliases '%s' and '%s' disagree on field '%s' of '%s'.",
						$previous['path'],
						$path,
						$fieldName,
						$colDef->getName(),
					));
				}
				$valuesByRecord[$recordId][$column] = ['path' => $path, 'value' => $value];
			}
		}

		$rootRecord = $recordsBySourceKey[$schema->getRepresentedSourceKey()] ?? throw new RuntimeException(sprintf(
			"Writable result for '%s' has no root source identity.",
			$schema->getCollectionName(),
		));

		// Expressões calculadas não entram em $schema->getSources(), logo são automaticamente somente leitura (0 alocação extra!).
		$tracked = new TrackedRepresentation(
			schema: $schema,
			recordsBySourceKey: $recordsBySourceKey,
			fieldBaseline: $baselines,
			occurrence: $occurrenceSource !== null ? ($recordsBySourceKey[$occurrenceSource->getPathKey()] ?? null) : null,
		);
		$this->session->representations->attach($representation, $tracked);

		// Relações aninhadas carregadas pela projeção (HasMany, BelongsTo, M2M).
		foreach ($schema->getRelations() as $relSchema) {
			$relPath = $relSchema->getPath();
			$relName = $relSchema->getRelationName();

			if (! $relSchema->isVisible() || ! array_key_exists($relPath, $visible)) {
				continue;
			}

			$rawChildren = $sourceRow[$relPath] ?? null;
			$childSchema = $relSchema->getRelatedSchema();
			$coverage = $loads[spl_object_id($relSchema)] ?? RelationCoverage::Unknown;

			if ($relSchema->isMany()) {
				$items = is_array($visible[$relPath]) ? $visible[$relPath] : [];
				$childRecords = [];
				$childOccurrenceSource = $confirmedFromStorage ? $relSchema->getOccurrenceSource() : null;
				$memberClass = null;
				foreach ($items as $idx => $item) {
					if (! is_object($item)) {
						continue;
					}
					$childRow = (is_array($rawChildren) && is_array($rawChildren[$idx] ?? null))
						? $rawChildren[$idx]
						: [];
					if (! $confirmedFromStorage && $this->shouldDeferUnidentifiedChild($item, $childSchema)) {
						continue;
					}
					$memberClass ??= $item::class;
					$child = $this->hydrateObject($item, $childSchema, $childRow, $visited, null, $loads, $childOccurrenceSource);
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

			$targetObj = $visible[$relPath];
			$deferredSingular = ! $confirmedFromStorage && is_object($targetObj)
				&& $this->shouldDeferUnidentifiedChild($targetObj, $childSchema);
			$targetRec = (is_object($targetObj) && ! $deferredSingular)
				? $this->hydrateObject($targetObj, $childSchema, is_array($rawChildren) ? $rawChildren : [], $visited, null, $loads)->rootRecord()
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

	private function findRootSource(RepresentationSchema $schema): ?RepresentationSource
	{
		foreach ($schema->getSources() as $source) {
			if ($source->isRoot()) {
				return $source;
			}
		}

		return null;
	}

	/**
	 * Resolve a PK da fonte raiz rejeitando qualquer divergência entre $explicitRootKey e PK presente no DTO.
	 *
	 * @param array<string, mixed> $sourceRow
	 * @param array<string, mixed> $visible
	 * @return array<string, mixed>
	 */
	private function resolveRootPrimaryKey(
		RepresentationSource $source,
		array $sourceRow,
		array $visible,
		?Key $explicitRootKey,
		string $collectionName,
	): array {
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

		$extracted = $this->extractSourcePrimaryKey($source, $sourceRow, $visible);
		if ($extracted === null) {
			throw new RuntimeException(sprintf(
				"Writable result for '%s' is missing primary key identity (%s).",
				$collectionName,
				implode(', ', $source->getCollection()->getPrimaryKey()),
			));
		}

		return $extracted;
	}

	/**
	 * Extrai a PK completa da fonte (em nomes de campos lógicos) a partir de $sourceRow (incluindo PK oculta)
	 * com fallback para propriedades visíveis do DTO.
	 *
	 * @param array<string, mixed> $sourceRow
	 * @param array<string, mixed> $visible
	 * @return array<string, mixed>|null
	 */
	private function extractSourcePrimaryKey(
		RepresentationSource $source,
		array $sourceRow,
		array $visible,
	): ?array {
		$colDef = $source->getCollection();
		if (! $colDef->hasPrimaryKey()) {
			return null;
		}

		$pkFields = $colDef->getPrimaryKey();
		$pkPaths = $source->getPrimaryKeyPaths();
		$pkMap = [];

		foreach ($pkFields as $idx => $fieldName) {
			$path = $pkPaths[$idx] ?? null;
			if ($path === null) {
				return null;
			}

			$value = null;
			if (array_key_exists($path, $sourceRow)) {
				$value = $sourceRow[$path];
			} elseif (array_key_exists($path, $visible)) {
				$value = $visible[$path];
			} else {
				return null;
			}

			if ($value === null) {
				return null;
			}

			$pkMap[$fieldName] = $value;
		}

		return $pkMap;
	}

	/**
	 * @param array<string, mixed> $sourceRow
	 * @param array<string, mixed> $scalars
	 */
	private function canSkipUnidentifiedSource(RepresentationSource $source, array $sourceRow, array $scalars): bool
	{
		foreach ($source->getFields() as $field) {
			$path = $field->getPath();
			$value = array_key_exists($path, $sourceRow) ? $sourceRow[$path] : ($scalars[$path] ?? null);
			if (! $field->shouldSkipWhenMissing() || $value !== null) {
				return false;
			}
		}

		return true;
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

		$rootSource = $this->findRootSource($childSchema);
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
