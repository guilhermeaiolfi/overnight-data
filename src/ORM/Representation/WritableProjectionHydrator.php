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
use ON\Data\Definition\Collection\FieldAliases;
use ON\Data\Key;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Representation\Sync\RepresentationReader;
use ON\Data\ORM\Write\EntityRef;
use ON\Data\ORM\Write\WriteIntent;
use ON\Data\Query\Result\FetchedRow;
use ON\Data\Record\Record;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\RepresentationSource;
use RuntimeException;
use function spl_object_id;
use function sprintf;
use WeakMap;

/** Bind fetched records or externally supplied identities to mapped baselines. */
final readonly class WritableProjectionHydrator
{
	public function __construct(private Session $session, private readonly ConversionGateway $gateway)
	{
	}

	public function attach(RepresentationSchema $schema, FetchedRow $row): void
	{
		$object = $row->object ?? throw new RuntimeException('Writable result requires a mapped object.');
		$this->hydrateObject($object, $schema, $row);
	}

	/**
	 * Attach mapped objects directly from contextual selections bound on managed records
	 * during a direct session read, without building FetchedRow wrappers.
	 *
	 * @param list<object> $objects
	 * @param WeakMap<object, array{Record, object}> $bindings
	 */
	public function attachBound(RepresentationSchema $schema, array $objects, WeakMap $bindings): void
	{
		$claimed = [];
		foreach ($objects as $object) {
			$binding = $bindings[$object] ?? throw new RuntimeException('Writable result requires a mapped object binding.');
			unset($bindings[$object]);
			$this->hydrateFromContext($object, $schema, $binding[0], $binding[1], $bindings, $claimed);
		}
	}

	/**
	 * @param WeakMap<object, array{Record, object}> $bindings
	 * @param array<int, true> $claimed
	 */
	private function hydrateFromContext(
		object $representation,
		RepresentationSchema $schema,
		Record $startingRecord,
		object $context,
		WeakMap $bindings,
		array &$claimed,
		?RepresentationSource $occurrenceSource = null,
	): TrackedRepresentation {
		$objectId = spl_object_id($representation);
		if (isset($claimed[$objectId])) {
			throw new RuntimeException("A mapped object cannot represent different fetched sources for '{$schema->getCollectionName()}'.");
		}
		$claimed[$objectId] = true;

		$entry = $startingRecord->context($context);
		if ($entry === null) {
			throw new RuntimeException("Writable result for '{$schema->getCollectionName()}' has no bound execution context.");
		}

		$existing = $this->session->representations->trackedOf($representation);
		$properties = (new RepresentationReader($this->gateway))->projectionValues($representation, $schema);
		$recordsBySourceKey = $baselines = [];
		$entrySources = $entry['sources'] ?? [];

		foreach ($schema->getSources() as $source) {
			$key = $source->getPathKey();
			$record = $entrySources[$key] ?? null;
			if ($record !== null && (! $record instanceof Record
				|| $record->collection !== $source->getCollection() || ! $record->hasKey()
				|| ! $this->session->records()->contains($record))) {
				throw new RuntimeException("Writable source '{$key}' must identify a managed record of the selected collection.");
			}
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
			unselectedBaseline: TrackedRepresentation::captureUnselectedBaseline($schema, $properties),
		);
		$this->session->representations->attach(
			$representation,
			$tracked,
			$entry['fields'] ?? null,
			$entry['values'] ?? [],
		);

		$entryRelations = $entry['relations'] ?? [];
		foreach ($schema->getRelations() as $relSchema) {
			$relPath = $relSchema->getPath();
			$relName = $relSchema->getRelationName();

			if (! $relSchema->isVisible() || ! array_key_exists($relPath, $properties)) {
				continue;
			}

			$relEntry = $entryRelations[$relPath] ?? null;
			$expectedMembers = $relEntry['members'] ?? [];
			$expectedContext = $relEntry['context'] ?? null;
			$expectedContexts = $relEntry['contexts'] ?? null;
			$childSchema = $relSchema->getRelatedSchema();
			$childOccurrenceSource = $relSchema->getOccurrenceSource();
			$coverage = $relEntry['coverage'] ?? RelationCoverage::Unknown;

			if ($relSchema->isMany()) {
				$items = $properties[$relPath] ?? [];
				if (! is_array($items)) {
					throw new RuntimeException("To-many relation '{$relPath}' must be an array or null.");
				}
				if (count($items) !== count($expectedMembers)) {
					throw new RuntimeException("Writable relation '{$relPath}' must retain all mapped items.");
				}
				$expectedPool = [];
				foreach ($expectedMembers as $index => $memberRecord) {
					$memberContext = $expectedContexts[$index] ?? $expectedContext;
					if (! $memberRecord instanceof Record || ! is_object($memberContext)) {
						throw new RuntimeException("Writable relation '{$relPath}' is missing bound child context.");
					}
					$slotKey = spl_object_id($memberRecord) . ':' . spl_object_id($memberContext);
					$expectedPool[$slotKey][] = [$memberRecord, $memberContext];
				}
				$childRecords = [];
				$memberClass = null;
				foreach ($items as $item) {
					if (! is_object($item) || ! isset($bindings[$item])) {
						throw new RuntimeException("Writable relation '{$relPath}' must retain each mapped object exactly once.");
					}
					[$childRecord, $childContext] = $bindings[$item];
					unset($bindings[$item]);
					$slotKey = spl_object_id($childRecord) . ':' . spl_object_id($childContext);
					if (empty($expectedPool[$slotKey])) {
						throw new RuntimeException("Writable relation '{$relPath}' must retain each mapped object exactly once.");
					}
					array_pop($expectedPool[$slotKey]);
					$memberClass ??= $item::class;
					$child = $this->hydrateFromContext(
						$item,
						$childSchema,
						$childRecord,
						$childContext,
						$bindings,
						$claimed,
						$childOccurrenceSource,
					);
					$childRecords[] = $child->rootRecord();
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
			$expectedTarget = $expectedMembers[0] ?? null;
			$expectedTargetContext = $expectedContexts[0] ?? $expectedContext;
			if ($expectedTarget === null) {
				if ($targetObj !== null) {
					throw new RuntimeException("Writable relation '{$relPath}' must retain its mapped object.");
				}
				$targetRec = null;
			} else {
				if (! is_object($targetObj) || ! isset($bindings[$targetObj])) {
					throw new RuntimeException("Writable relation '{$relPath}' must retain its mapped object.");
				}
				[$childRecord, $childContext] = $bindings[$targetObj];
				unset($bindings[$targetObj]);
				if ($childRecord !== $expectedTarget || $childContext !== $expectedTargetContext) {
					throw new RuntimeException("Writable relation '{$relPath}' must retain its mapped object.");
				}
				$targetRec = $this->hydrateFromContext(
					$targetObj,
					$childSchema,
					$childRecord,
					$childContext,
					$bindings,
					$claimed,
					$childOccurrenceSource,
				)->rootRecord();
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

		if ($tracked->relationBaselines !== []) {
			$this->session->representations->refreshRelations($representation, $tracked);
		}

		return $tracked;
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
		$this->session->records()->atomic(function () use ($representation, $schema, $rootKey): void {
			$this->hydrateObject($representation, $schema, explicitRootKey: $rootKey);
		});
	}

	private function hydrateObject(
		object $representation,
		RepresentationSchema $schema,
		?FetchedRow $row = null,
		?Key $explicitRootKey = null,
		?RepresentationSource $occurrenceSource = null,
	): TrackedRepresentation {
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
			$record = $row !== null
				? ($row->sources[$key] ?? null)
				: $this->bindAdopted($source, $properties, $explicitRootKey);
			if ($row !== null && $record !== null && (! $record instanceof Record
				|| $record->collection !== $source->getCollection() || ! $record->hasKey()
				|| ! $this->session->records()->contains($record))) {
				throw new RuntimeException("Writable source '{$key}' must identify a managed record of the selected collection.");
			}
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
			unselectedBaseline: TrackedRepresentation::captureUnselectedBaseline($schema, $properties),
		);
		$this->session->representations->attach($representation, $tracked, $row?->fieldBindings, $row?->computed ?? []);

		foreach ($schema->getRelations() as $relSchema) {
			$relPath = $relSchema->getPath();
			$relName = $relSchema->getRelationName();

			if (! $relSchema->isVisible() || ! array_key_exists($relPath, $properties)) {
				continue;
			}

			$children = $row?->relations[$relPath] ?? null;
			$childSchema = $relSchema->getRelatedSchema();
			$childOccurrenceSource = $row !== null ? $relSchema->getOccurrenceSource() : null;
			$coverage = $row?->coverage[$relPath] ?? RelationCoverage::Unknown;

			if ($relSchema->isMany()) {
				$items = $properties[$relPath] ?? [];
				if (! is_array($items)) {
					throw new RuntimeException("To-many relation '{$relPath}' must be an array or null.");
				}
				$childRecords = [];
				$memberClass = null;
				$ordered = $row?->childrenFor($relPath, $items);
				foreach ($items as $key => $item) {
					if (! is_object($item)) {
						continue;
					}
					$childRow = $ordered[$key] ?? null;
					if ($row === null && $this->shouldDeferUnidentifiedChild($item, $childSchema)) {
						continue;
					}
					$memberClass ??= $item::class;
					$child = $this->hydrateObject($item, $childSchema, $childRow, occurrenceSource: $childOccurrenceSource);
					$childRecords[] = $child->rootRecord();
				}
				if ($row === null && $childRecords !== []) {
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
				? $this->hydrateObject($targetObj, $childSchema, $children, occurrenceSource: $childOccurrenceSource)->rootRecord()
				: null;
			if ($row === null && $targetRec !== null) {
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

		if ($tracked->relationBaselines !== []) {
			$this->session->representations->refreshRelations($representation, $tracked);
		}

		return $tracked;
	}

	/** Different structural sources can identify the same record, including through shared fields. */
	private function checkAlias(array &$seen, Record $record, FieldNode $field, mixed $value): void
	{
		$id = spl_object_id($record);
		$name = $field->getFieldName();
		$key = $record->collection->fieldAliases()->canonical($name);
		$previous = $seen[$id][$key] ?? null;
		if ($previous !== null && ! FieldAliases::valuesEqual($previous['value'], $value)) {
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
