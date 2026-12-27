<?php

declare(strict_types=1);

namespace ON\Data\ORM\Sync;

use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_replace;
use function array_values;
use BackedEnum;
use Closure;
use function count;
use DateTimeInterface;
use function implode;
use function in_array;
use function intdiv;
use InvalidArgumentException;
use function is_array;
use function is_object;
use function is_string;
use function json_encode;
use const JSON_THROW_ON_ERROR;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Definition\Relation\ReferenceSide;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationTarget;
use ON\Data\Key;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\PropertySnapshot;
use ON\Data\ORM\Persistence\Session;
use function ON\Data\ORM\Relation\foreignKeyFieldMap;
use ON\Data\ORM\Relation\RelationMetadataResolver;
use ON\Data\ORM\Representation\ProjectionTracker;
use ON\Data\ORM\Representation\StructuralValue;
use ON\Data\ORM\Representation\TrackedRepresentation;
use function ON\Data\ORM\Support\collectionPrimaryKey;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\EntityRef;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\PendingBulkWrite;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\ORM\Write\WriteIntent;
use function ON\Data\Record\extractKeyTuple;
use function ON\Data\Record\fieldValuesEqual;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use function ON\Data\Record\specKey;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\SchemaFields;
use RuntimeException;
use function spl_object_id;
use function sprintf;
use function var_export;
use WeakMap;

/**
 * Sincronização centralizada e agnóstica ao tipo de relação:
 * - Constrói diretamente os ChangeSets mutáveis desta tentativa (sem motor paralelo nem cópias intermediárias);
 * - Observa DTOs elegíveis uma única vez, realiza descoberta tardia e recursiva de objetos novos em relações
 *   elegíveis (inclusive sem baseline, sem destruir membros desconhecidos), respeitando ignore(), ciclos,
 *   chaves ambíguas e deduplicação por identidade de instância;
 * - Distingue PATCHes explícitos ordenados por array de representações/DTOs independentes (SYNC-001 + ESC-005);
 * - Bloqueia alteração de PK em linha existente pré-SQL e congela todos os ChangeSets emitidos ao final.
 */
final class Synchronizer
{
	/** @var array<int, array<int, ChangeSet>> */
	private array $byRecord = [];

	private int $submissionPhase = 0;

	/** @var array<string, list<int>> */
	private array $collectivePhases = [];

	/** @var array<string, array<int, int>> */
	private array $collectionPhases = [];

	private ?RecordStore $references = null;

	/** @var array<int, array<string, array{value: mixed, ordered: bool}>> */
	private array $scalarContributions = [];

	/** @var array<int, array<string, list<array{value: mixed, collection: string}>>> Unchanged assignments asserted by edited Computed setters for conflict detection. */
	private array $computedAssertions = [];

	/** @var list<array{owner: Record, change: RelationLink|RelationReplace|ReplacementEdits}> */
	private array $queuedRelations = [];

	/** @var array<int, array<string, ReplacementEdits>> */
	private array $replacements = [];

	/** @var array<int, WriteIntent> */
	private array $pendingObjectIntents = [];

	/** @var array<int, CreatedDto> */
	private array $discoveredByOid = [];

	/** @var array<int, true> */
	private array $traversedOids = [];

	/** @var array<string, list<list<string>>> */
	private array $uniqueSpecs = [];

	/** @var array<string, array<string, array<string, bool>>> Indica se a chave veio da descoberta. */
	private array $knownUniqueKeys = [];

	/** @var WeakMap<CollectionInterface, RepresentationSchema> */
	private WeakMap $defaultSchemas;

	private ?Session $activeSession = null;
	private ?RecordStore $activeRecords = null;
	private ?SyncObservationSnapshot $activeObservations = null;
	private PropertySnapshot $reader;

	/** @param (Closure(Key): Record)|null $resolveReference */
	public function __construct(
		private readonly ?RecordStore $records = null,
		private readonly ?Closure $resolveReference = null,
		private readonly ?ConversionGateway $gateway = null,
	) {
		$this->defaultSchemas = new WeakMap();
	}

	/**
	 * @param list<WriteIntent|PendingBulkWrite|ChangeSet|Record|PendingReplacement|array{owner: Record, change: RelationLink}> $pending
	 * @return list<ChangeSet>
	 */
	public function synchronize(
		ProjectionTracker $representations,
		array $pending = [],
		?Session $session = null,
		?SyncObservationSnapshot $observations = null,
	): array {
		$this->activeSession = $session;
		$this->activeRecords = $session?->records() ?? $this->records;
		$observations ??= new SyncObservationSnapshot();
		$this->activeObservations = $observations;
		$this->discoveredByOid = [];
		$explicitCreations = [];

		/** @var array<int, array<int, Record>> $pendingDeletes */
		$pendingDeletes = [];
		/** @var list<ChangeSet> $extraChanges */
		$extraChanges = [];

		try {
			$pending = $this->withoutSupersededReplacements($pending);
			$phases = $this->submissionPhases($pending);
			$dtoPhases = $this->indexWriteIntents($pending, $observations, $phases);
			$this->reader = new PropertySnapshot($this->gateway);

			// Diff das projeções rastreadas + descoberta tardia e recursiva em relações elegíveis
			foreach ($representations->participating($observations) as $dto => ['tracked' => $tracked, 'includeRelations' => $includeRelations]) {
				$rootRecord = $tracked->rootRecord();
				$this->submissionPhase = $dtoPhases[spl_object_id($dto)] ?? 0;
				$captured = $this->captureProjectionScalars($dto, $tracked, $rootRecord, $this->reader->read($dto, $tracked->schema->getGroupedValuePaths()), $includeRelations);
				$this->submissionPhase = 0;
				$observations->recordScalars($dto, $captured);

				if (! $includeRelations) {
					continue;
				}

				$this->syncObjectRelations(
					$dto,
					$rootRecord,
					$tracked->schema,
					$tracked,
					$representations,
				);
			}

			// Lote único de pendências: WriteIntents, deletes, bulks e relações explícitas
			foreach ($pending as $index => $item) {
				$this->submissionPhase = $phases[$index];
				if ($item instanceof WriteIntent) {
					$attachment = $this->applyWriteIntent($item, $representations);
					if ($attachment !== null) {
						$explicitCreations[] = $attachment;
					}
				} elseif ($item instanceof Record) {
					$pendingDeletes[$this->phaseFor($item->collection)][spl_object_id($item)] = $item;
				} elseif ($item instanceof PendingBulkWrite) {
					$extraChanges[] = $item->toChangeSet()->atSubmissionPhase($this->submissionPhase);
				} elseif ($item instanceof ChangeSet) {
					$extraChanges[] = $item;
				} elseif ($item instanceof PendingReplacement) {
					$name = $item->relation->getName();
					$this->queuedRelations[] = [
						'owner' => $item->owner,
						'change' => $this->replacements[spl_object_id($item->owner)][$name]
							?? new RelationReplace($name, $item->targets, submissionPhase: $this->submissionPhase),
					];
				} else {
					$this->queuedRelations[] = $item;
				}
			}

			// Later write intents can still contribute edits to an earlier replacement.
			foreach ($this->queuedRelations as $i => ['change' => $change]) {
				if ($change instanceof ReplacementEdits) {
					$this->queuedRelations[$i]['change'] = $change->resolve($observations);
				}
			}
			$this->validateRelationGraph();
			$this->applyQueuedRelations();
			$result = $this->finalizeChangeSets($pendingDeletes, $extraChanges);

			$observations->close($this->discoveredByOid, $explicitCreations);

			return $result;
		} finally {
			$this->discoveredByOid = [];
			$this->byRecord = [];
			$this->submissionPhase = 0;
			$this->collectivePhases = [];
			$this->collectionPhases = [];
			$this->references = null;
			$this->scalarContributions = [];
			$this->computedAssertions = [];
			$this->queuedRelations = [];
			$this->replacements = [];
			$this->pendingObjectIntents = [];
			$this->traversedOids = [];
			$this->uniqueSpecs = [];
			$this->knownUniqueKeys = [];
			$this->activeSession = null;
			$this->activeRecords = null;
			$this->activeObservations = null;
			unset($this->reader);
		}
	}

	/**
	 * @param list<WriteIntent|PendingBulkWrite|ChangeSet|Record|PendingReplacement|array{owner: Record, change: RelationLink}> $pending
	 * @return list<WriteIntent|PendingBulkWrite|ChangeSet|Record|PendingReplacement|array{owner: Record, change: RelationLink}>
	 */
	private function withoutSupersededReplacements(array $pending): array
	{
		$latest = [];
		foreach ($pending as $index => $item) {
			if (! $item instanceof PendingReplacement || ! $item->relation->getCardinality()->isMany()) {
				continue;
			}
			$owner = spl_object_id($item->owner);
			$name = $item->relation->getName();
			if (isset($latest[$owner][$name])) {
				unset($pending[$latest[$owner][$name]]);
			}
			$latest[$owner][$name] = $index;
		}

		return array_values($pending);
	}

	/**
	 * @param list<WriteIntent|PendingBulkWrite|ChangeSet|Record|PendingReplacement|array{owner: Record, change: RelationLink}> $pending
	 * @return list<int>
	 */
	private function submissionPhases(array $pending): array
	{
		$phases = [];
		$phase = 0;
		foreach ($pending as $item) {
			if ($item instanceof PendingBulkWrite) {
				$phases[] = ++$phase;
				$this->collectivePhases[$item->collection->getName()][] = $phase;
				++$phase;
			} elseif ($item instanceof PendingReplacement) {
				$phases[] = ++$phase;
				$relation = $item->relation;
				$edits = $item->beginEdits($phase);
				if ($edits !== null) {
					$this->replacements[spl_object_id($item->owner)][$relation->getName()] = $edits;
				}
				$collections = [];
				$link = $relation->getRelationPath()->fixedStep();
				if ($link !== null) {
					$affected = $link->referenceSide === ReferenceSide::SOURCE ? $link->source : $link->target;
					$collections[$affected->getName()] = true;
				} else {
					foreach ($relation->getForeignKeySpecs() as $spec) {
						$collections[$spec->owningCollection] = true;
					}
				}
				foreach (array_keys($collections ?: [RelationTarget::requireFixed($relation)->getCollection()->getName() => true]) as $name) {
					$this->collectivePhases[$name][] = $phase;
				}
				++$phase;
			} else {
				$phases[] = $phase;
			}
		}

		return $phases;
	}

	private function phaseFor(CollectionInterface $collection): int
	{
		$name = $collection->getName();
		$boundaries = $this->collectivePhases[$name] ?? [];
		if ($boundaries === [] || $this->submissionPhase === 0) {
			return 0;
		}
		if (isset($this->collectionPhases[$name][$this->submissionPhase])) {
			return $this->collectionPhases[$name][$this->submissionPhase];
		}

		$start = 0;
		$end = count($boundaries);
		while ($start < $end) {
			$middle = intdiv($start + $end, 2);
			if ($boundaries[$middle] < $this->submissionPhase) {
				$start = $middle + 1;
			} else {
				$end = $middle;
			}
		}

		return $this->collectionPhases[$name][$this->submissionPhase] = ($boundaries[$start - 1] ?? -1) + 1;
	}

	/**
	 * @param list<WriteIntent|PendingBulkWrite|ChangeSet|Record|PendingReplacement|array{owner: Record, change: RelationLink}> $pending
	 * @param list<int> $phases
	 * @return array<int, int>
	 */
	private function indexWriteIntents(array $pending, SyncObservationSnapshot $observations, array $phases): array
	{
		$dtoPhases = [];
		foreach ($pending as $index => $item) {
			if (! $item instanceof WriteIntent || $item->isInvalidated()) {
				continue;
			}
			$this->activeSession ??= $item->ownerSession();
			$this->activeRecords ??= $item->ownerSession()->records();

			$explicitDto = $item->explicitTrackedDto();
			if ($explicitDto !== null) {
				$observations->recordExplicitUpdate($explicitDto);
				// Sync observes one current snapshot, associated with the last explicit submission.
				$dtoPhases[spl_object_id($explicitDto)] = $phases[$index];
			}

			$obj = $item->targetObject();
			if ($obj === null) {
				continue;
			}
			$objId = spl_object_id($obj);
			if (isset($this->pendingObjectIntents[$objId])) {
				$prev = $this->pendingObjectIntents[$objId];
				if ($prev->targetCollection() !== $item->targetCollection() || $prev->operation() !== $item->operation()) {
					throw new RuntimeException(sprintf(
						"Conflicting WriteIntents for the same object instance on '%s'.",
						$item->targetCollection()->getName(),
					));
				}
				if ($item->operation() === ChangeOperation::Create) {
					throw new RuntimeException(sprintf(
						"Duplicate create() WriteIntent for the same object instance on '%s'.",
						$item->targetCollection()->getName(),
					));
				}
				if ($prev->hasRecord() && $item->hasRecord() && $prev->internalRecord() !== $item->internalRecord()) {
					throw new RuntimeException(sprintf(
						"Conflicting WriteIntents for the same object instance on '%s' with different identities.",
						$item->targetCollection()->getName(),
					));
				}
			}
			$this->pendingObjectIntents[$objId] = $item;
		}

		return $dtoPhases;
	}

	/**
	 * @param array<string, mixed> $props
	 * @return array<string, mixed>
	 */
	private function captureProjectionScalars(
		object $dto,
		TrackedRepresentation $tracked,
		Record $rootRecord,
		array $props,
		bool $includeRelations,
	): array {
		$rootCollection = $rootRecord->collection;
		$confirmedRoot = $includeRelations && $this->uniqueSpecsFor($rootCollection) !== []
			? $rootRecord->fields()
			: null;
		$observedRoot = $confirmedRoot;
		// Compartilha o array de baseline enquanto os valores observados coincidirem.
		$captured = $tracked->fieldBaseline;
		$observedCount = 0;

		foreach ($tracked->schema->getSources() as $source) {
			$targetRec = $tracked->recordForSourceKey($source->getPathKey());
			if ($targetRec === null) {
				continue;
			}
			$indexRoot = $observedRoot !== null && $source->isRepresented();
			foreach ($source->getFields() as $field) {
				$path = $field->getPath();
				if (! array_key_exists($path, $props)) {
					continue;
				}
				$currentValue = $props[$path];
				if ($indexRoot) {
					$column = $field->getFieldName();
					if (! array_key_exists($column, $observedRoot) || $observedRoot[$column] !== $currentValue) {
						$observedRoot[$column] = $currentValue;
					}
				}
				if (! $field->isWritable() || $field->isImplicit()) {
					continue;
				}
				$hasBaseline = array_key_exists($path, $tracked->fieldBaseline);
				$unchanged = $hasBaseline && $currentValue === $tracked->fieldBaseline[$path];
				++$observedCount;
				if (! $unchanged) {
					$captured[$path] = $currentValue;
				}
				if ($unchanged) {
					continue;
				}

				$column = $field->getFieldName();
				$this->applyScalar($targetRec, ChangeOperation::Update, $column, $currentValue, allowOrderedPatchOverwrite: false);
			}
		}

		// Observe and synchronize writable Computed nodes using structural baselines and changed-only assignments.
		$observedComputed = [];
		$representedPath = $tracked->schema->getRepresentedPath();
		foreach ($tracked->schema->getComputedNodes() as $computed) {
			$path = $computed->getPath();
			if (! array_key_exists($path, $props)) {
				continue;
			}
			$currentValue = $props[$path];
			$observedComputed[$path] = true;
			$captured[$path] = StructuralValue::snapshot($currentValue);
			++$observedCount;

			if (! $computed->isWritable()) {
				continue;
			}
			$baselineEntry = $tracked->computedBaseline[$path] ?? null;
			if ($baselineEntry !== null && StructuralValue::equals($currentValue, $baselineEntry['snapshot'])) {
				continue;
			}

			$assignments = $computed->decompose($currentValue);
			$baselineDecomposed = $baselineEntry['decomposed'] ?? null;
			if ($baselineDecomposed === null && $baselineEntry !== null && array_key_exists('raw', $baselineEntry)) {
				$needsDecomposed = false;
				foreach ($assignments as $outputKey => $_) {
					$outputField = $computed->getOutputs()[$outputKey];
					$targetRec = $tracked->recordForSourceKey($outputField->getSourcePathKey());
					if ($targetRec === null || ! $targetRec->has($outputField->getFieldName())) {
						$needsDecomposed = true;

						break;
					}
				}
				if ($needsDecomposed) {
					$baselineDecomposed = $computed->decompose($baselineEntry['raw']);
				}
			}
			foreach ($assignments as $outputKey => $assignedValue) {
				$outputField = $computed->getOutputs()[$outputKey];
				$targetRec = $tracked->recordForSourceKey($outputField->getSourcePathKey());
				if ($targetRec === null) {
					throw new RuntimeException(sprintf(
						"Computed '%s' cannot write '%s.%s' because its source record is not bound.",
						$path,
						$outputField->getCollectionName(),
						$outputField->getFieldName(),
					));
				}

				$column = $outputField->getFieldName();
				if ($targetRec->has($column)) {
					$hasKnownBaseline = true;
					$baselineValue = $targetRec->get($column);
				} elseif ($baselineDecomposed !== null && array_key_exists($outputKey, $baselineDecomposed)) {
					$hasKnownBaseline = true;
					$baselineValue = $baselineDecomposed[$outputKey];
				} else {
					$hasKnownBaseline = false;
					$baselineValue = null;
				}

				if ($hasKnownBaseline && fieldValuesEqual($assignedValue, $baselineValue)) {
					$this->computedAssertions[spl_object_id($targetRec)][$column][] = [
						'value' => $assignedValue,
						'collection' => $targetRec->collection->getName(),
					];

					continue;
				}

				if (! $outputField->isWritable()) {
					throw new RuntimeException(sprintf(
						"Computed '%s' cannot write read-only field '%s.%s'.",
						$path,
						$outputField->getCollectionName(),
						$column,
					));
				}

				if ($observedRoot !== null && $outputField->getSourcePath() === $representedPath) {
					if (! array_key_exists($column, $observedRoot) || $observedRoot[$column] !== $assignedValue) {
						$observedRoot[$column] = $assignedValue;
					}
				}

				$this->applyScalar($targetRec, ChangeOperation::Update, $column, $assignedValue, allowOrderedPatchOverwrite: false);
			}
		}

		// Detect intentional edits to otherwise writable, unambiguously mapped unselected fields.
		$extended = [];
		$origin = $tracked->schema->getOrigin();
		foreach ($props as $path => $currentValue) {
			if (! is_string($path)) {
				continue;
			}
			if (array_key_exists($path, $tracked->unselectedBaseline)
				&& $currentValue === $tracked->unselectedBaseline[$path]) {
				continue;
			}
			$fieldDef = TrackedRepresentation::unselectedWritableField($tracked->schema, $path);
			if ($fieldDef === null) {
				continue;
			}
			if ($rootCollection->hasRelation($path)
				&& ((is_object($currentValue) && ! $currentValue instanceof DateTimeInterface && ! $currentValue instanceof BackedEnum)
					|| (is_array($currentValue) && $fieldDef->getType() !== 'json'))) {
				continue;
			}
			$fieldNode = SchemaFields::bindField($rootCollection, $origin, $path, $path);
			$sourcePath = $fieldNode->getSourcePath();
			$targetRec = $tracked->recordForSourceKey($fieldNode->getSourcePathKey());
			if ($targetRec === null) {
				continue;
			}
			if ($tracked->schema->hasFieldForSource($sourcePath, $fieldNode->getFieldName())) {
				continue;
			}
			if ($observedRoot !== null && $sourcePath === $representedPath) {
				$column = $fieldNode->getFieldName();
				if (! array_key_exists($column, $observedRoot) || $observedRoot[$column] !== $currentValue) {
					$observedRoot[$column] = $currentValue;
				}
			}
			++$observedCount;
			$captured[$path] = $currentValue;
			$extended[$path] = $fieldNode;
			$this->applyScalar($targetRec, ChangeOperation::Update, $fieldNode->getFieldName(), $currentValue, allowOrderedPatchOverwrite: false);
		}

		if ($extended !== []) {
			$this->activeObservations?->recordExtendedFields($dto, $extended);
		}

		if ($confirmedRoot !== null) {
			$this->indexLocalUniqueKeys($rootCollection, $confirmedRoot);
			if ($confirmedRoot !== $observedRoot) {
				$this->indexLocalUniqueKeys($rootCollection, $observedRoot);
			}
		}
		if ($observedCount !== count($captured)) {
			foreach ($captured as $path => $_) {
				if (isset($extended[$path]) || isset($observedComputed[$path])) {
					continue;
				}
				$field = $tracked->schema->hasField((string) $path)
					? $tracked->schema->getField((string) $path)
					: null;
				if ($field === null || ! $field->isWritable() || ! array_key_exists($path, $props)
					|| $tracked->recordForField($field) === null
				) {
					unset($captured[$path]);
				}
			}
		}

		return $captured;
	}

	private function applyWriteIntent(WriteIntent $item, ProjectionTracker $representations): ?CreatedDto
	{
		$rootValues = null;
		if ($item->hasRecord() && $this->uniqueSpecsFor($item->targetCollection()) !== []) {
			$rootValues = $item->rootScalarValues($this->reader);
			$record = $item->internalRecord();
			$this->indexLocalUniqueKeys($record->collection, array_replace($record->fields(), $rootValues));
		}
		$item->applyToSync($this, $this->reader, $rootValues);
		$attachment = $item->createdDtoAttachment();
		if ($attachment !== null) {
			$dto = $attachment->dto;
			$this->observeRootScalars($dto, $attachment->schema, $this->reader->read($dto, $attachment->schema->getGroupedValuePaths()));
		}
		$obj = $item->targetObject();
		if ($obj !== null && ! $item->isTrackedDtoUpdate()) {
			$tracked = $representations->trackedOf($obj);
			if ($tracked === null || ! $tracked->ignored) {
				$this->syncObjectRelations(
					$obj,
					$item->internalRecord(),
					$item->targetSchema(),
					$tracked,
					$representations,
				);
			}
		}

		return $attachment;
	}

	private function applyQueuedRelations(): void
	{
		foreach ($this->queuedRelations as ['owner' => $owner, 'change' => $delta]) {
			$oid = spl_object_id($owner);
			$phase = array_key_first($this->byRecord[$oid] ?? []) ?? 0;
			$cs = $this->byRecord[$oid][$phase] ??= ChangeSet::relational($owner);
			$this->applyRelation($cs, $delta);
		}
	}

	/**
	 * @param array<int, array<int, Record>> $pendingDeletes
	 * @param list<ChangeSet> $extraChanges
	 * @return list<ChangeSet>
	 */
	private function finalizeChangeSets(array $pendingDeletes, array $extraChanges): array
	{
		foreach ($this->computedAssertions as $oid => $fields) {
			foreach ($fields as $column => $assertions) {
				$contribution = $this->scalarContributions[$oid][$column] ?? null;
				if ($contribution === null) {
					continue;
				}
				foreach ($assertions as $assertion) {
					if (! fieldValuesEqual($contribution['value'], $assertion['value'])) {
						throw new RuntimeException(sprintf(
							'Sync conflict on %s.%s between representations/intents (%s vs %s).',
							$assertion['collection'],
							$column,
							var_export($contribution['value'], true),
							var_export($assertion['value'], true),
						));
					}
				}
			}
		}

		// Aplicar remoções individuais (preservando Create + Delete na mesma tentativa)
		foreach ($pendingDeletes as $phase => $deletes) {
			foreach ($deletes as $oid => $rec) {
				$existing = $this->byRecord[$oid][$phase] ?? null;
				$del = ChangeSet::delete($rec)->atSubmissionPhase($phase);
				if ($existing !== null && $existing->operation === ChangeOperation::Create) {
					$extraChanges[] = $del;

					continue;
				}

				if ($existing !== null) {
					foreach ($existing->relations() as $delta) {
						$this->applyRelation($del, $delta);
					}
				}
				$this->byRecord[$oid][$phase] = $del;
			}
		}

		$result = [];
		foreach ($this->byRecord as $changes) {
			foreach ($changes as $change) {
				$result[] = $change;
			}
		}
		$result = [...$result, ...$extraChanges];
		foreach ($result as $cs) {
			$cs->freeze();
		}

		return $result;
	}

	/** @internal Deduplica referências por chave durante a sincronização, sem publicá-las na sessão. */
	public function reference(Key $key): Record
	{
		if ($this->resolveReference !== null) {
			return ($this->resolveReference)($key);
		}

		return ($this->references ??= new RecordStore())->identify($key);
	}

	/** @internal Garante um ChangeSet::create() para $record (inclusive quando sem campos explícitos). */
	public function ensureCreate(Record $record): void
	{
		$oid = spl_object_id($record);
		$phase = $this->phaseFor($record->collection);
		$this->byRecord[$oid][$phase] ??= ChangeSet::create($record)->atSubmissionPhase($phase);
	}

	/**
	 * @internal Registra contribuição escalar diretamente no ChangeSet do Record, validando PK imutável e conflitos.
	 * Apenas PATCHes explícitos e ordenados por array ($allowOrderedPatchOverwrite = true) podem sobrepor
	 * uma contribuição anterior que também veio exclusivamente de PATCH ordenado por array.
	 */
	public function applyScalar(
		Record $record,
		ChangeOperation $operation,
		string $column,
		mixed $value,
		bool $allowOrderedPatchOverwrite = false,
	): void {
		if ($operation === ChangeOperation::Update) {
			$this->assertImmutablePrimaryKey($record, $column, $value);
		}

		$oid = spl_object_id($record);
		$phase = $this->phaseFor($record->collection);
		$cs = $this->byRecord[$oid][$phase] ??= ($operation === ChangeOperation::Create
			? ChangeSet::create($record)
			: ChangeSet::update($record))->atSubmissionPhase($phase);

		$existing = $this->scalarContributions[$oid][$column] ?? null;
		if ($existing !== null && ! fieldValuesEqual($existing['value'], $value) && ! ($allowOrderedPatchOverwrite && $existing['ordered'])) {
			throw new RuntimeException(sprintf(
				"Sync conflict on %s.%s between representations/intents (%s vs %s).",
				$record->collection->getName(),
				$column,
				var_export($existing['value'], true),
				var_export($value, true),
			));
		}
		// Once a representation contributes, subsequent patches must agree with it across the batch.
		$this->scalarContributions[$oid][$column] = [
			'value' => $value,
			'ordered' => $allowOrderedPatchOverwrite && ($existing['ordered'] ?? true),
		];

		$cs->set($column, $value);
	}

	/** @internal */
	public function queueRelation(Record $owner, RelationLink|RelationReplace $delta): void
	{
		$this->queuedRelations[] = ['owner' => $owner, 'change' => $delta];
	}

	/**
	 * Percorre relações baselinadas e relações elegíveis sem baseline (cobertura Unknown) de $ownerDto.
	 */
	private function syncObjectRelations(
		object $ownerDto,
		Record $ownerRecord,
		?RepresentationSchema $schema,
		?TrackedRepresentation $tracked,
		ProjectionTracker $representations,
		?array $props = null,
	): void {
		$ownerOid = spl_object_id($ownerDto);
		if (isset($this->traversedOids[$ownerOid])) {
			return;
		}
		$this->traversedOids[$ownerOid] = true;

		$props ??= $this->reader->read($ownerDto);
		$ownerCol = $ownerRecord->collection;
		/** @var array<string, true> $handledProps */
		$handledProps = [];
		/** @var array<string, true> $handledRelationNames */
		$handledRelationNames = [];

		// Passada A: relações com baseline já registrado na representação
		if ($tracked !== null) {
			foreach ($tracked->relationBaselines as $relProp => $meta) {
				$relName = $meta['relationName'] ?? $relProp;
				$handledProps[$relProp] = true;
				$handledRelationNames[$relName] = true;

				if (! array_key_exists($relProp, $props)) {
					continue;
				}

				$this->activeObservations?->recordRelation($ownerDto, $relProp, $props[$relProp]);

				$relDef = $ownerCol->hasRelation($relName) ? $ownerCol->getRelation($relName) : null;
				$isWritable = $relDef === null || RelationMetadataResolver::hasPlanner($relDef);
				$childSchema = ($schema !== null && $schema->hasRelation($relProp))
					? $schema->getRelation($relProp)->getRelatedSchema()
					: null;

				$replacement = $this->replacements[spl_object_id($ownerRecord)][$relName] ?? null;
				$handledItems = [];
				if (isset($meta['occurrences']) && $meta['coverage'] !== RelationCoverage::Unknown) {
					$before = $replacement?->snapshot->membersAt($ownerDto, $relProp);
					$baseline = $before === null ? $meta['occurrences'] : $representations->occurrencesOf($before);
					$handledItems = $this->syncOccurrences($ownerRecord, $relName, $baseline, $representations, $props[$relProp] ?? []);
				}
				if ($replacement !== null) {
					$this->applyLocalEdits($replacement, $ownerDto, $relProp, $props[$relProp], $childSchema, $representations, $meta['members'], $handledItems);

					continue;
				}
				$currentMembers = $this->extractMemberRecords(
					$props[$relProp],
					$meta['singular'],
					$relDef,
					$childSchema,
					$isWritable,
					$representations,
				);
				$baselineMembers = [];
				foreach ($meta['members'] as $member) {
					$baselineMembers[spl_object_id($member)] = $member;
				}

				foreach ($currentMembers as $oid => $member) {
					if (! isset($baselineMembers[$oid]) && ! isset($handledItems[$oid])) {
						$this->queueRelation($ownerRecord, new RelationLink($relName, 'link', $member, Origin::Inferred));
					}
				}

				$onOwner = $relDef instanceof AbstractRelation && $relDef->foreignKeyOnOwner() === true;
				if ($meta['coverage'] !== RelationCoverage::Unknown
					&& (! $meta['singular'] || ! $onOwner || $currentMembers === [])
				) {
					foreach ($baselineMembers as $oid => $oldMember) {
						if (! isset($currentMembers[$oid]) && ! isset($handledItems[$oid])) {
							$this->queueRelation($ownerRecord, new RelationLink($relName, 'unlink', $oldMember, Origin::Inferred));
						}
					}
				}
			}
		}

		// Passada B: relações declaradas no RepresentationSchema mas sem baseline na representação (cobertura Unknown)
		if ($schema !== null) {
			foreach ($schema->getRelations() as $relSchema) {
				$relProp = $relSchema->getPath();
				$relName = $relSchema->getRelationName();
				if (isset($handledProps[$relProp]) || isset($handledRelationNames[$relName])) {
					continue;
				}
				$handledProps[$relProp] = true;
				$handledRelationNames[$relName] = true;

				if (! $relSchema->isVisible() || ! array_key_exists($relProp, $props)) {
					continue;
				}

				$relDef = $relSchema->getDefinition();
				if (! RelationMetadataResolver::hasPlanner($relDef)) {
					continue;
				}

				$this->syncUnknownRelation(
					$ownerDto,
					$ownerRecord,
					$relProp,
					$relDef,
					$relSchema->isSingle(),
					$props[$relProp],
					$relSchema->getRelatedSchema(),
					$representations,
				);
			}
		}

		// Passada C: relações elegíveis da CollectionInterface sem baseline nem entrada no schema (cobertura Unknown)
		foreach ($ownerCol->getRelations() as $relDef) {
			$relName = $relDef->getName();
			if (isset($handledProps[$relName]) || isset($handledRelationNames[$relName])) {
				continue;
			}
			if (! array_key_exists($relName, $props)) {
				continue;
			}
			if ($schema !== null && $schema->hasPath($relName)) {
				continue;
			}
			if (! RelationMetadataResolver::hasPlanner($relDef)) {
				continue;
			}

			$val = $props[$relName];
			if ($ownerCol->hasField($relName) && ! is_object($val) && ! is_array($val)) {
				continue;
			}
			$this->syncUnknownRelation(
				$ownerDto,
				$ownerRecord,
				$relName,
				$relDef,
				$relDef->getCardinality() === RelationCardinality::SINGLE,
				$val,
				null,
				$representations,
			);
		}
	}

	/**
	 * @param array<int, array{Record, Record}> $baseline
	 * @return array<int, true> Targets with an exact edit that needs no target-wide link or unlink.
	 */
	private function syncOccurrences(
		Record $owner,
		string $relation,
		array $baseline,
		ProjectionTracker $tracker,
		mixed $items,
	): array {
		if (! is_array($items)) {
			throw new RuntimeException('To-many relation property must be an array or null.');
		}
		$handled = [];
		$targetOnly = [];
		foreach ($items as $item) {
			if (! is_object($item)) {
				throw new RuntimeException('Relation members must be objects.');
			}
			$tracked = $tracker->trackedOf($item);
			if ($tracked?->occurrence === null) {
				$targetOnly[spl_object_id(ReplacementSnapshot::memberIdentity($item, $tracker, $this->pendingObjectIntents))] = true;

				continue;
			}
			$occurrence = $tracked->occurrence;
			$id = spl_object_id($occurrence);
			if (isset($baseline[$id])) {
				unset($baseline[$id]);

				continue;
			}
			// Objects from another projection may already represent an existing link.
			$link ??= $owner->collection->getRelation($relation)->getRelationPath()->resolveStep(0);
			$keys ??= $owner->scalarTuple($link->keys->getLeftFields());
			if ($occurrence->isDeleted() || $occurrence->collection !== $link->target || $keys === null
				|| $keys !== $occurrence->scalarTuple($link->keys->getRightFields())) {
				throw new RuntimeException('Membership does not match the relation endpoints.');
			}
			$handled[spl_object_id($tracked->rootRecord())] = true;
		}
		foreach ($baseline as [$occurrence, $target]) {
			$id = spl_object_id($target);
			if (isset($targetOnly[$id])) {
				throw new RuntimeException("Ambiguous edit on '{$relation}'. Keep the loaded item instead of a target-only reference.");
			}
			$this->queueRelation($owner, new RelationLink($relation, 'unlink', $target, Origin::Inferred, $occurrence));
			$handled[$id] = true;
		}

		return $handled;
	}

	private function applyLocalEdits(
		ReplacementEdits $replacement,
		object $dto,
		string $path,
		mixed $items,
		?RepresentationSchema $schema,
		ProjectionTracker $tracker,
		array $baseline,
		array $unlinked = [],
	): void {
		if ($items !== null && ! is_array($items)) {
			throw new RuntimeException('To-many relation property must be an array or null.');
		}
		[$added, $removed] = $replacement->snapshot->changes($dto, $path, $items ?? [], $tracker, $baseline, $this->pendingObjectIntents);
		$links = $this->extractMemberRecords($added, false, $replacement->relation, $schema, true, $tracker);
		// Losing the last visible item on a page does not remove the entire target.
		$replacement->apply($links, array_diff_key($removed, $unlinked));
	}

	private function syncUnknownRelation(
		object $ownerDto,
		Record $ownerRecord,
		string $property,
		RelationInterface $relation,
		bool $singular,
		mixed $value,
		?RepresentationSchema $childSchema,
		ProjectionTracker $representations,
	): void {
		$this->activeObservations?->recordRelation($ownerDto, $property, $value);
		$replacement = $this->replacements[spl_object_id($ownerRecord)][$relation->getName()] ?? null;
		if ($replacement !== null) {
			$this->applyLocalEdits($replacement, $ownerDto, $property, $value, $childSchema, $representations, []);
			$this->activeObservations?->recordNewRelation(new DiscoveredRelation($ownerDto, $property, $relation->getName(), false, []));

			return;
		}
		$members = $this->extractMemberRecords($value, $singular, $relation, $childSchema, true, $representations);
		if ($members === []) {
			return;
		}

		$relationName = $relation->getName();
		foreach ($members as $member) {
			$this->queueRelation($ownerRecord, new RelationLink($relationName, 'link', $member, Origin::Inferred));
		}

		$this->activeObservations?->recordNewRelation(new DiscoveredRelation(
			$ownerDto,
			$property,
			$relationName,
			$singular,
			array_values($members),
		));
	}

	/**
	 * @return array<int, Record>
	 */
	private function extractMemberRecords(
		mixed $value,
		bool $singular,
		?RelationInterface $relDef,
		?RepresentationSchema $childSchema,
		bool $isWritable,
		ProjectionTracker $representations,
	): array {
		if ($value === null) {
			return [];
		}

		if ($singular) {
			if (! is_object($value)) {
				throw new RuntimeException('Singular relation property must be an object or null.');
			}
			$items = [$value];
		} else {
			if (! is_array($value)) {
				throw new RuntimeException('To-many relation property must be an array or null.');
			}
			$items = $value;
		}

		$relationPath = $relDef?->getRelationPath();
		$targetCol = $relationPath?->destination;
		if ($relDef !== null && $childSchema !== null && $targetCol !== $childSchema->getCollection()) {
			throw new RuntimeException('Relation member schema belongs to another collection.');
		}
		$records = [];

		foreach ($items as $item) {
			if ($item instanceof Record) {
				$this->assertTargetCollection($item->collection, $relDef, $targetCol);
				$records[spl_object_id($item)] = $item;

				continue;
			}

			if ($item instanceof EntityRef) {
				if ($this->activeRecords !== null && $item->ownerSession()->records() !== $this->activeRecords) {
					throw new InvalidArgumentException('EntityRef in relation property belongs to a different Session.');
				}
				$rec = $item->internalRecord();
				$this->assertTargetCollection($rec->collection, $relDef, $targetCol);
				$records[spl_object_id($rec)] = $rec;

				continue;
			}

			if ($item instanceof WriteIntent) {
				if ($this->activeRecords !== null && $item->ownerSession()->records() !== $this->activeRecords) {
					throw new InvalidArgumentException('WriteIntent in relation property belongs to a different Session.');
				}
				$rec = $item->internalRecord();
				$this->assertTargetCollection($rec->collection, $relDef, $targetCol);
				$records[spl_object_id($rec)] = $rec;

				continue;
			}

			if (! is_object($item)) {
				throw new RuntimeException('Relation member must be a tracked representation, new object, EntityRef, WriteIntent, or Record.');
			}

			$trackedItem = $representations->trackedOf($item);
			if ($trackedItem !== null) {
				$rec = $trackedItem->rootRecord();
				$this->assertTargetCollection($rec->collection, $relDef, $targetCol);
				// ignore() preserva referência de identidade, mas nunca percorre relações nem sincroniza o objeto ignorado.
				if (! $trackedItem->ignored) {
					$this->syncObjectRelations($item, $rec, $trackedItem->schema, $trackedItem, $representations);
				}
				$records[spl_object_id($rec)] = $rec;

				continue;
			}

			$itemOid = spl_object_id($item);
			$pendingIntent = $this->pendingObjectIntents[$itemOid] ?? null;
			if ($pendingIntent !== null) {
				$rec = $pendingIntent->internalRecord();
				$this->assertTargetCollection($rec->collection, $relDef, $targetCol);
				$this->syncObjectRelations($item, $rec, $pendingIntent->targetSchema(), null, $representations);
				$records[spl_object_id($rec)] = $rec;

				continue;
			}

			if (isset($this->discoveredByOid[$itemOid])) {
				$rec = $this->discoveredByOid[$itemOid]->record;
				$this->assertTargetCollection($rec->collection, $relDef, $targetCol);
				$records[spl_object_id($rec)] = $rec;

				continue;
			}

			if ($relDef === null || $targetCol === null) {
				throw new RuntimeException('Cannot discover unadopted object in relation without CollectionInterface definition.');
			}
			if (! $isWritable) {
				throw new RuntimeException(sprintf(
					"Relation '%s.%s' is read-only or has no registered persistence planner.",
					$relDef->getParent()->getName(),
					$relDef->getName(),
				));
			}

			$rec = $this->discoverNewObject($item, $targetCol, $childSchema, $representations);
			$records[spl_object_id($rec)] = $rec;
		}

		return $records;
	}

	/**
	 * Descobre e registra um objeto novo encontrado em uma relação elegível, validando chaves ambíguas
	 * e percorrendo recursivamente suas próprias relações elegíveis.
	 *
	 */
	private function discoverNewObject(
		object $item,
		CollectionInterface $targetCol,
		?RepresentationSchema $childSchema,
		ProjectionTracker $representations,
	): Record {
		$this->activeSession?->bindCollection($targetCol);

		$props = $this->reader->read($item, $childSchema?->getGroupedValuePaths() ?? []);

		[$scalars, $effectiveSchema] = $this->extractDiscoveredScalars($targetCol, $childSchema, $props);

		$this->indexLocalUniqueKeys($targetCol, $scalars, discovered: true);

		$newRec = new Record($targetCol);

		$this->observeRootScalars($item, $effectiveSchema, $props);

		$oid = spl_object_id($item);
		$this->discoveredByOid[$oid] = new CreatedDto($item, $newRec, $effectiveSchema);

		$this->ensureCreate($newRec);
		foreach ($scalars as $col => $val) {
			$this->applyScalar($newRec, ChangeOperation::Create, $col, $val, allowOrderedPatchOverwrite: false);
		}

		$this->syncObjectRelations($item, $newRec, $childSchema, null, $representations, $props);

		return $newRec;
	}

	/**
	 * Extrai colunas escalares de um objeto recém-descoberto sem gravar propriedades de relação,
	 * expressões calculadas, caminhos planos de outras coleções ou placeholders null de PK.
	 *
	 * @param array<string, mixed> $props
	 * @return array{array<string, mixed>, RepresentationSchema} Values and the complete schema for tracking this child.
	 */
	private function extractDiscoveredScalars(
		CollectionInterface $collection,
		?RepresentationSchema $schema,
		array $props,
	): array {
		$baseSchema = $schema ?? $this->defaultSchemaFor($collection);
		$pkColSet = array_flip(collectionPrimaryKey($collection));
		$scalars = [];
		$present = [];
		$extraFields = [];

		if ($schema !== null) {
			foreach ($schema->rootValues($props) as $column => $value) {
				if (! isset($pkColSet[$column])) {
					$scalars[$column] = $value;
				} elseif ($value !== null) {
					$present[$column] = $value;
				}
			}
		}

		// An assigned identity requires explicit lifecycle intent.
		foreach ($pkColSet as $fieldName => $_) {
			if (isset($props[$fieldName])) {
				$present[$fieldName] = $props[$fieldName];
			}
		}

		if ($present !== []) {
			throw new RuntimeException(sprintf(
				"Ambiguous identity on '%s': untracked object carries primary key %s without explicit create(), update(), or adopt().",
				$collection->getName(),
				json_encode($present, JSON_THROW_ON_ERROR),
			));
		}

		foreach ($props as $prop => $val) {
			$propName = (string) $prop;
			if ($schema?->hasPath($propName)) {
				continue;
			}
			if (! $collection->hasField($propName)) {
				continue;
			}
			$col = $propName;

			if (isset($pkColSet[$col])) {
				continue;
			}
			if (array_key_exists($col, $scalars) && $scalars[$col] !== $val) {
				throw new RuntimeException(sprintf(
					"Conflicting scalar values on discovered '%s.%s' (%s vs %s).",
					$collection->getName(),
					$col,
					var_export($scalars[$col], true),
					var_export($val, true),
				));
			}
			$scalars[$col] = $val;
			if (! $baseSchema->hasPath($propName)) {
				$extraFields[] = SchemaFields::bindField($collection, $baseSchema->getOrigin(), $propName, $propName);
			}
		}

		return [$scalars, $baseSchema->withAdditionalFields(...$extraFields)];
	}

	/** @return list<list<string>> */
	private function uniqueSpecsFor(CollectionInterface $collection): array
	{
		$name = $collection->getName();
		if (! isset($this->uniqueSpecs[$name])) {
			$pk = collectionPrimaryKey($collection);
			$this->uniqueSpecs[$name] = array_values(array_filter(
				$collection->getUniqueKeys(),
				static fn (array $columns): bool => $columns !== $pk,
			));
		}

		return $this->uniqueSpecs[$name];
	}

	/** @param array<string, mixed> $values */
	private function indexLocalUniqueKeys(CollectionInterface $collection, array $values, bool $discovered = false): void
	{
		$name = $collection->getName();
		foreach ($this->uniqueSpecsFor($collection) as $columns) {
			$tuple = extractKeyTuple($columns, $values);
			if ($tuple === null) {
				continue;
			}

			$spec = specKey($columns);
			$encoded = RecordStore::encodeTuple($tuple);
			$record = $this->activeRecords?->findUnique($collection, $columns, $tuple);
			$previous = $this->knownUniqueKeys[$name][$spec][$encoded] ?? null;
			if ($previous === true || ($discovered && ($previous === false || $record !== null))) {
				throw new RuntimeException(sprintf(
					"Ambiguous unique key on '%s' (%s): discovered object matches an existing or duplicate record.",
					$name,
					implode(', ', $columns),
				));
			}
			if ($record === null) {
				$this->knownUniqueKeys[$name][$spec][$encoded] = $discovered;
			}
		}
	}

	/**
	 * Valida pré-SQL:
	 * 1) Conflitos de atribuição de pai diferente na mesma coluna FK do mesmo filho (HasMany/BelongsTo);
	 * 2) Ciclos dirigidos de dependência de FK entre registros cujas chaves referenciadas ainda não estão confirmadas.
	 */
	private function validateRelationGraph(): void
	{
		/** @var array<int, array<string, Record>> childOid => fkCol => parentRecord */
		$assignedFkParent = [];
		/** @var array<int, array<int, string>> childOid => parentOid => relationName */
		$dependencies = [];

		foreach ($this->queuedRelations as ['owner' => $owner, 'change' => $delta]) {
			$ownerCol = $owner->collection;
			if (! $ownerCol->hasRelation($delta->relation)) {
				continue;
			}
			$relDef = $ownerCol->getRelation($delta->relation);

			if ($delta instanceof RelationLink) {
				if ($delta->action !== 'link') {
					continue;
				}
				$targets = [$delta->target];
			} else {
				$targets = $delta->targets;
			}

			$onOwner = $relDef instanceof AbstractRelation ? $relDef->foreignKeyOnOwner() : null;
			if ($onOwner === null) {
				continue;
			}

			$fk = foreignKeyFieldMap($relDef, $onOwner);
			foreach ($targets as $target) {
				$child = $onOwner ? $owner : $target;
				$parent = $onOwner ? $target : $owner;
				$childOid = spl_object_id($child);
				$parentOid = spl_object_id($parent);
				foreach ($fk as $fkCol => $parentRefCol) {
					if (isset($assignedFkParent[$childOid][$fkCol]) && $assignedFkParent[$childOid][$fkCol] !== $parent) {
						throw new RuntimeException(sprintf(
							"Conflicting parent link on '%s.%s' via relation '%s'.",
							$child->collection->getName(),
							$fkCol,
							$delta->relation,
						));
					}
					$assignedFkParent[$childOid][$fkCol] = $parent;
					if (! $parent->has($parentRefCol)) {
						$dependencies[$childOid][$parentOid] = $delta->relation;
					}
				}
			}
		}

		if ($dependencies === []) {
			return;
		}

		// DFS de 3 cores (0 = não visitado, 1 = em visita, 2 = concluído)
		/** @var array<int, int> $color */
		$color = [];
		$visit = static function (int $node) use (&$visit, &$color, $dependencies): void {
			$color[$node] = 1;
			foreach ($dependencies[$node] ?? [] as $dep => $relName) {
				$state = $color[$dep] ?? 0;
				if ($state === 1) {
					throw new RuntimeException(sprintf(
						"Cyclic foreign-key dependency detected among unconfirmed records via relation '%s'.",
						$relName,
					));
				}
				if ($state === 0) {
					$visit($dep);
				}
			}
			$color[$node] = 2;
		};

		foreach (array_keys($dependencies) as $node) {
			if (($color[$node] ?? 0) === 0) {
				$visit($node);
			}
		}
	}

	private function defaultSchemaFor(CollectionInterface $collection): RepresentationSchema
	{
		if ($this->activeSession !== null) {
			return $this->activeSession->defaultSchemaFor($collection);
		}

		return $this->defaultSchemas[$collection] ??= SchemaFields::defaultSchema($collection);
	}

	/** @param array<string, mixed> $props */
	private function observeRootScalars(object $dto, RepresentationSchema $schema, array $props): void
	{
		if ($this->activeObservations === null) {
			return;
		}
		foreach ($schema->getSources() as $source) {
			if (! $source->isRepresented()) {
				continue;
			}
			foreach ($source->getFields() as $field) {
				$path = $field->getPath();
				if (array_key_exists($path, $props)) {
					$this->activeObservations->recordScalar($dto, $path, $props[$path]);
				}
			}
		}
		foreach ($schema->getComputedNodes() as $computed) {
			$path = $computed->getPath();
			if (array_key_exists($path, $props)) {
				$this->activeObservations->recordScalar($dto, $path, StructuralValue::snapshot($props[$path]));
			}
		}
	}

	private function assertTargetCollection(CollectionInterface $actual, ?RelationInterface $relDef, ?CollectionInterface $expected): void
	{
		if ($relDef === null) {
			return;
		}
		if ($expected === null) {
			throw new RuntimeException('Cannot write a relation without a fixed result collection.');
		}
		if ($actual->getName() !== $expected->getName() || $actual->getRegistry() !== $expected->getRegistry()) {
			throw new InvalidArgumentException(sprintf(
				"Relation '%s' expects target collection '%s', got '%s'.",
				$relDef->getName(),
				$expected->getName(),
				$actual->getName(),
			));
		}
	}

	private function assertImmutablePrimaryKey(Record $record, string $column, mixed $value): void
	{
		if (! $record->hasKey() || ! in_array($column, collectionPrimaryKey($record->collection), true)) {
			return;
		}

		$confirmedPk = $record->key()->getValues();
		if (($confirmedPk[$column] ?? null) !== $value) {
			throw new LogicException(sprintf(
				"Cannot modify primary key column '%s.%s' on an existing Record.",
				$record->collection->getName(),
				$column,
			));
		}
	}

	private function applyRelation(ChangeSet $cs, RelationLink|RelationReplace $incoming): void
	{
		foreach ($cs->relations() as $existing) {
			if ($existing->relation !== $incoming->relation) {
				continue;
			}

			if ($existing instanceof RelationLink && $incoming instanceof RelationLink) {
				if ($existing->target !== $incoming->target) {
					continue;
				}
				if ($existing->action !== $incoming->action) {
					throw new RuntimeException(sprintf(
						"Conflicting relation intents on '%s': %s vs %s for the same target.",
						$incoming->relation,
						$existing->action,
						$incoming->action,
					));
				}

				if ($existing->occurrence !== $incoming->occurrence) {
					continue;
				}

				return; // mesmo delta deduplicado
			}

			if ($existing instanceof RelationReplace && $incoming instanceof RelationReplace) {
				continue;
			}
			[$link, $replace] = $existing instanceof RelationLink ? [$existing, $incoming] : [$incoming, $existing];
			$inTargets = in_array($link->target, $replace->targets, true);
			// A local edit can remove one occurrence while another still represents this target.
			if ($link->action === 'unlink' && $link->origin === Origin::Inferred && $link->occurrence !== null) {
				continue;
			}
			if (($link->action === 'link') !== $inTargets) {
				throw new RuntimeException(sprintf(
					"Conflicting relation intents on '%s': %s vs %s.",
					$incoming->relation,
					$existing instanceof RelationLink ? $existing->action : 'replace',
					$incoming instanceof RelationLink ? $incoming->action : 'replace',
				));
			}
		}

		if ($incoming instanceof RelationReplace) {
			$cs->replace($incoming->relation, $incoming->targets, $incoming->origin, $incoming->submissionPhase);
		} elseif ($incoming->action === 'link') {
			$cs->link($incoming->relation, $incoming->target, $incoming->origin);
		} else {
			$cs->unlink($incoming->relation, $incoming->target, $incoming->origin, $incoming->occurrence);
		}
	}
}
