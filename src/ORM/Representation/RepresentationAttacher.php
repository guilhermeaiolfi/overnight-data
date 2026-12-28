<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation;

use function array_combine;
use function array_key_exists;
use Closure;
use function count;
use function implode;
use InvalidArgumentException;
use function is_array;
use function is_object;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\PropertySnapshot;
use ON\Data\ORM\Write\EntityRef;
use ON\Data\ORM\Write\WriteIntent;
use ON\Data\Query\Result\ConfirmedComputation;
use ON\Data\Query\Result\ResultContext;
use function ON\Data\Record\extractKeyTuple;
use function ON\Data\Record\fieldValuesEqual;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\RepresentationSource;
use RuntimeException;
use function spl_object_id;
use function sprintf;
use WeakMap;

/** Single attachment mechanism for writable queries, adoption, manual loads, and post-commit creations. */
final readonly class RepresentationAttacher
{
	/** @param Closure(CollectionInterface): CollectionInterface $bindCollection */
	public function __construct(
		private RecordStore $records,
		private RepresentationTracker $tracker,
		private ConversionGateway $gateway,
		private Closure $bindCollection,
	) {
	}

	/**
	 * @param list<object> $objects
	 * @param WeakMap<object, array{Record, object}> $bindings
	 */
	public function attachQuery(RepresentationSchema $schema, array $objects, WeakMap $bindings): void
	{
		$this->records->atomic(function () use ($schema, $objects, $bindings): void {
			$reader = new PropertySnapshot($this->gateway);
			foreach ($objects as $object) {
				$this->attachGraph($object, $schema, $reader, $bindings);
			}
		});
	}

	/** Adopt an external representation by identity without confirming its values in the store. */
	public function adopt(object $dto, RepresentationSchema $schema, ?Key $rootKey = null): void
	{
		$this->records->atomic(fn () => $this->attachGraph(
			$dto,
			$schema,
			new PropertySnapshot($this->gateway),
			explicitRootKey: $rootKey,
		));
	}

	/** @param array<string, mixed> $row */
	public function loadRecord(CollectionInterface $collection, array $row, object $dto, RepresentationSchema $schema): Record
	{
		if (($root = $this->tracker->trackedOrReservedRoot($dto)) !== null) {
			$this->tracker->assertSameRoot($dto, $collection);
			if ($root->hasKey() && ($tuple = extractKeyTuple($collection->getPrimaryKey(), $row)) !== null) {
				$this->tracker->assertSameRoot($dto, $collection->getKeyFromRecord(array_combine($collection->getPrimaryKey(), $tuple)));
			}
			$matched = $this->records->findMatchingUnique($collection, $row);
			if ($matched === null) {
				throw new InvalidArgumentException("Conflicting identity: object already tracked for '{$root->collection->getName()}' cannot be attached to '{$collection->getName()}'.");
			}
			$this->tracker->assertSameRoot($dto, $matched);
		}

		return $this->records->ingestAndAttach(
			$collection,
			$row,
			fn (Record $record) => $this->attachRecord($dto, $schema, $record, $row),
		);
	}

	/** @param array<string, mixed> $confirmedRow Confirmed fields on the record; overrides DTO values in the baseline. */
	public function attachRecord(
		object $dto,
		RepresentationSchema $schema,
		Record $record,
		array $confirmedRow = [],
		?PropertySnapshot $reader = null,
	): TrackedRepresentation {
		$this->tracker->assertSameRoot($dto, $record);
		$key = $schema->getRepresentedSourceKey();
		$existing = $this->tracker->trackedOf($dto);
		if ($existing !== null) {
			if ($confirmedRow === []) {
				return $existing;
			}
			$next = clone $existing;
			$rootKey = $existing->schema->getRepresentedSourceKey();
			$fieldBindings = [];
			$computedValues = [];
			$addedComputed = [];
			foreach ($existing->schema->fieldBindings() as $path => [$source, $field]) {
				if ($source === $rootKey && array_key_exists($field, $confirmedRow)) {
					$next->fieldBaseline[$path] = $confirmedRow[$field];
					$fieldBindings[$path] = [$source, $field];
				}
			}
			if ($rootKey === $key) {
				$groupedPaths = $schema->getGroupedPaths();
				$nodesToAdd = [];
				$existingBindings = $next->schema->getBindings();
				foreach ($schema->fieldBindings() as $path => [$source, $field]) {
					if ($source !== $key) {
						continue;
					}
					if ($next->schema->hasPath($path)) {
						$existingNode = $existingBindings[$path] ?? null;
						$incomingNode = $schema->hasField($path) ? $schema->getField($path) : null;
						$promoting = $existingNode instanceof FieldNode
							&& $incomingNode !== null
							&& $existingNode->isImplicit()
							&& ! $incomingNode->isImplicit()
							&& $existingNode->getCollection() === $incomingNode->getCollection()
							&& $existingNode->getFieldName() === $incomingNode->getFieldName()
							&& $existingNode->getSourcePath() === $incomingNode->getSourcePath();
						if (! $promoting && (! $existingNode instanceof FieldNode || $incomingNode === null || ! $existingNode->sameBinding($incomingNode))) {
							throw new InvalidArgumentException("Conflicting projection binding for path '{$path}' on '{$record->collection->getName()}'.");
						}
						if (! $promoting) {
							continue;
						}
					}
					if (! array_key_exists($field, $confirmedRow)) {
						continue;
					}
					if ($schema->hasField($path)) {
						$nodesToAdd[] = [$schema->getField($path), $groupedPaths[$path] ?? null];
					}
					$next->fieldBaseline[$path] = $confirmedRow[$field];
					$fieldBindings[$path] = [$source, $field];
				}
				foreach ($schema->getComputedNodes() as $computed) {
					$path = $computed->getPath();
					if ($next->schema->hasPath($path)) {
						$existingNode = $existingBindings[$path] ?? null;
						if (! $existingNode instanceof ComputedNode || ! $existingNode->sameBinding($computed)) {
							throw new InvalidArgumentException("Conflicting projection binding for path '{$path}' on '{$record->collection->getName()}'.");
						}

						continue;
					}
					$nodesToAdd[] = [$computed, $groupedPaths[$path] ?? null];
					$addedComputed[$path] = true;
				}
				$next->extendSchemaNodes($nodesToAdd);
			}
			$dtoProperties = null;
			foreach ($next->schema->getComputedNodes() as $computed) {
				$path = $computed->getPath();
				$isNew = isset($addedComputed[$path]);
				$inputs = [];
				$missing = [];
				$touched = false;
				foreach ($computed->getInputs() as $inputName => $inputField) {
					$srcKey = $inputField->getSourcePathKey();
					$fieldName = $inputField->getFieldName();
					if ($srcKey === $rootKey && array_key_exists($fieldName, $confirmedRow)) {
						$inputs[$inputName] = $confirmedRow[$fieldName];
						$touched = true;
					} elseif (! $isNew) {
						$srcRecord = $next->recordForSourceKey($srcKey);
						if ($srcRecord !== null && $srcRecord->has($fieldName)) {
							$inputs[$inputName] = $srcRecord->get($fieldName);
						} elseif ($srcRecord === null && $inputField->shouldSkipWhenMissing()) {
							$inputs[$inputName] = null;
						} else {
							$missing[] = $inputName;
						}
					} else {
						$missing[] = $inputName;
					}
				}
				if (! $touched && ! $isNew) {
					continue;
				}
				if ($missing !== []) {
					if ($isNew && $computed->isWritable()) {
						$dtoProperties ??= ($reader ?? new PropertySnapshot($this->gateway))->read($dto, $schema->getGroupedValuePaths());
						if (array_key_exists($path, $dtoProperties)) {
							throw new InvalidArgumentException("Missing confirmed inputs for '{$path}': " . implode(', ', $missing) . '.');
						}
					}

					continue;
				}
				$computedValues[$path] = new ConfirmedComputation($computed, $inputs);
				$next->computedBaseline[$path] = ['snapshot' => TrackedRepresentation::snapshotComputed($computedValues[$path]->value(), $path)];
			}

			return $this->tracker->replaceTracked($dto, $next, $fieldBindings, $computedValues);
		}
		$properties = ($reader ?? new PropertySnapshot($this->gateway))->read($dto, $schema->getGroupedValuePaths());
		$fieldBindings = [];
		$computedValues = [];
		if ($confirmedRow !== []) {
			// A manually supplied DTO can already contain edits relative to this confirmed row.
			foreach ($schema->fieldBindings() as $path => [$source, $field]) {
				if ($source === $key && array_key_exists($field, $confirmedRow)) {
					$properties[$path] = $confirmedRow[$field];
					$fieldBindings[$path] = [$source, $field];
				}
			}
			foreach ($schema->getComputedNodes() as $computed) {
				$inputs = [];
				$missing = [];
				foreach ($computed->getInputs() as $inputName => $inputField) {
					$fieldName = $inputField->getFieldName();
					if ($inputField->getSourcePathKey() !== $key || ! array_key_exists($fieldName, $confirmedRow)) {
						$missing[] = $inputName;

						continue;
					}
					$inputs[$inputName] = $confirmedRow[$fieldName];
				}
				$path = $computed->getPath();
				if ($missing !== []) {
					if ($computed->isWritable() && array_key_exists($path, $properties)) {
						throw new InvalidArgumentException("Missing confirmed inputs for '{$path}': " . implode(', ', $missing) . '.');
					}

					continue;
				}
				$computedValues[$path] = new ConfirmedComputation($computed, $inputs);
				$properties[$path] = $computedValues[$path]->value();
			}
		}

		return $this->tracker->attach($dto, $schema, [$key => $record], $properties, $fieldBindings, $computedValues);
	}

	/** @param WeakMap<object, array{Record, object}>|null $bindings */
	private function attachGraph(
		object $dto,
		RepresentationSchema $schema,
		PropertySnapshot $reader,
		?WeakMap $bindings = null,
		?Key $explicitRootKey = null,
	): TrackedRepresentation {
		$existing = $this->tracker->trackedOf($dto);
		$properties = $reader->read($dto, $schema->getGroupedValuePaths());
		$entry = null;
		if ($bindings !== null) {
			[$sources, $entry] = $this->consumeBinding($dto, $schema, $bindings, $existing);
		} else {
			$sources = $this->adoptedSources($dto, $schema, $properties, $explicitRootKey, $existing);
		}
		if ($existing !== null) {
			return $existing;
		}

		// Register before descending so a shared or cyclic object has one baseline.
		$tracked = $this->tracker->attach($dto, $schema, $sources, $properties, $entry?->fields(), $entry?->values() ?? []);
		foreach ($schema->getRelations() as $relation) {
			$path = $relation->getPath();
			if (! $relation->isVisible() || ! array_key_exists($path, $properties)) {
				continue;
			}

			$value = $properties[$path];
			$many = $relation->isMany();
			$items = $value === null ? [] : ($many ? $value : [$value]);
			if (! is_array($items)) {
				throw new RuntimeException("To-many relation '{$path}' must be an array or null.");
			}

			$selection = $entry?->relation($path) ?? [];
			if ($bindings !== null) {
				$this->validateMembers($path, $items, $selection, $bindings);
			}

			$childSchema = $relation->getRelatedSchema();
			$members = [];
			$memberClass = null;
			foreach ($items as $item) {
				if (! is_object($item) || ($bindings === null && $this->deferUnidentifiedChild($item, $childSchema, $reader))) {
					continue;
				}
				$memberClass ??= $item::class;
				$members[] = $this->attachGraph($item, $childSchema, $reader, $bindings)->rootRecord();
			}

			$coverage = $selection['coverage'] ?? RelationCoverage::Unknown;
			if ($bindings === null && $members !== []) {
				$coverage = $many ? RelationCoverage::Partial : RelationCoverage::Full;
			}
			$this->tracker->trackRelation(
				$dto,
				$path,
				$coverage,
				$members,
				singular: ! $many,
				filtered: $coverage === RelationCoverage::Partial,
				relationName: $relation->getRelationName(),
				memberClass: $memberClass,
				mappedItems: $items,
			);
		}

		return $tracked;
	}

	/**
	 * @param WeakMap<object, array{Record, object}> $bindings
	 * @return array{array<int|string, Record>, ResultContext}
	 */
	private function consumeBinding(object $dto, RepresentationSchema $schema, WeakMap $bindings, ?TrackedRepresentation $existing): array
	{
		[$start, $context] = $bindings[$dto] ?? throw new RuntimeException('Writable result requires a mapped object binding.');
		unset($bindings[$dto]);
		$entry = $start->context($context);
		if (! $entry instanceof ResultContext) {
			throw new RuntimeException("Writable result for '{$schema->getCollectionName()}' has no bound execution context.");
		}

		$rootKey = $schema->getRepresentedSourceKey();
		$sources = [];
		foreach ($schema->getSources() as $source) {
			$key = $source->getPathKey();
			$record = $entry->source($key);
			if ($record !== null && ($record->collection !== $source->getCollection() || ! $record->hasKey()
				|| ! $this->records->contains($record))) {
				throw new RuntimeException("Writable source '{$key}' must identify a managed record of the selected collection.");
			}
			if ($existing !== null) {
				if ($key === $rootKey) {
					$this->tracker->assertSameRoot($dto, $record ?? throw new RuntimeException("Writable result for '{$schema->getCollectionName()}' has no root source identity."));
				} elseif ($existing->recordForSourceKey($key) !== $record) {
					throw new RuntimeException("A tracked object cannot represent different fetched sources for '{$schema->getCollectionName()}'.");
				}
			}
			if ($record !== null) {
				$sources[$key] = $record;
			}
		}

		return [$sources, $entry];
	}

	/**
	 * Constructors may reorder objects. Match each occurrence by record and context before consuming it.
	 *
	 * @param array<array-key, mixed> $items
	 * @param array<string, mixed> $selection
	 * @param WeakMap<object, array{Record, object}> $bindings
	 */
	private function validateMembers(string $path, array $items, array $selection, WeakMap $bindings): void
	{
		$expected = $selection['members'] ?? [];
		if (count($items) !== count($expected)) {
			throw new RuntimeException("Writable relation '{$path}' must retain all mapped items.");
		}
		$remaining = [];
		foreach ($expected as $index => $record) {
			$context = $selection['contexts'][$index] ?? $selection['context'] ?? null;
			if (! $record instanceof Record || ! is_object($context)) {
				throw new RuntimeException("Writable relation '{$path}' is missing bound child context.");
			}
			$key = spl_object_id($record) . ':' . spl_object_id($context);
			$remaining[$key] = ($remaining[$key] ?? 0) + 1;
		}
		foreach ($items as $item) {
			if (! is_object($item) || ! isset($bindings[$item])) {
				throw new RuntimeException("Writable relation '{$path}' must retain each mapped object exactly once.");
			}
			[$record, $context] = $bindings[$item];
			$key = spl_object_id($record) . ':' . spl_object_id($context);
			if (empty($remaining[$key])) {
				throw new RuntimeException("Writable relation '{$path}' must retain each mapped object exactly once.");
			}
			--$remaining[$key];
		}
	}

	/**
	 * @param array<array-key, mixed> $properties
	 * @return array<int|string, Record>
	 */
	private function adoptedSources(object $dto, RepresentationSchema $schema, array $properties, ?Key $explicitRootKey, ?TrackedRepresentation $existing): array
	{
		if ($existing !== null) {
			$root = $schema->getSource($schema->getRepresentedPath());
			if ($root !== null) {
				$identity = $this->adoptedRootKey($root, $properties, $explicitRootKey);
				$collection = ($this->bindCollection)($root->getCollection());
				$this->tracker->assertSameRoot($dto, $collection->getKeyFromRecord($identity));
			}

			return $existing->recordsBySourceKey;
		}

		$records = $seen = [];
		foreach ($schema->getSources() as $source) {
			$record = $this->bindAdopted($source, $properties, $explicitRootKey);
			if ($record === null) {
				continue;
			}
			$records[$source->getPathKey()] = $record;
			$recordId = spl_object_id($record);
			foreach ($source->getFields() as $field) {
				$path = $field->getPath();
				if (! array_key_exists($path, $properties)) {
					continue;
				}
				$name = $field->getFieldName();
				$previous = $seen[$recordId][$name] ?? null;
				if ($previous !== null && ! fieldValuesEqual($previous['value'], $properties[$path])) {
					throw new RuntimeException(sprintf(
						"Projection aliases '%s' and '%s' disagree on field '%s' of '%s'.",
						$previous['path'],
						$path,
						$name,
						$record->collection->getName(),
					));
				}
				$seen[$recordId][$name] = ['path' => $path, 'value' => $properties[$path]];
			}
		}

		return $records;
	}

	/** @param array<array-key, mixed> $properties */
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

		$collection = ($this->bindCollection)($source->getCollection());

		return $this->records->identify($collection->getKeyFromRecord($key));
	}

	/**
	 * @param array<array-key, mixed> $visible
	 * @return array<string, mixed>
	 */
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

		return $this->adoptedKey($source, $visible) ?? throw new RuntimeException(sprintf(
			"Writable result for '%s' is missing primary key identity (%s).",
			$collectionName,
			implode(', ', $source->getCollection()->getPrimaryKey()),
		));
	}

	/**
	 * @param array<array-key, mixed> $visible
	 * @return array<string, mixed>|null
	 */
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

	/** Defer new adopted children with no populated PK; reject partially populated composite PKs immediately. */
	private function deferUnidentifiedChild(object $child, RepresentationSchema $childSchema, PropertySnapshot $reader): bool
	{
		if ($this->tracker->trackedOf($child) !== null) {
			return false;
		}
		if ($child instanceof Record || $child instanceof EntityRef || $child instanceof WriteIntent) {
			return true;
		}
		$source = $childSchema->getSource($childSchema->getRepresentedPath());
		if ($source === null || ! $source->getCollection()->hasPrimaryKey()) {
			return false;
		}
		$visible = $reader->read($child, $childSchema->getGroupedFieldPaths());
		$pkFields = $source->getCollection()->getPrimaryKey();
		$pkPaths = $source->getPrimaryKeyPaths();
		$present = 0;
		foreach ($pkFields as $idx => $field) {
			$path = $pkPaths[$idx] ?? $field;
			if ((array_key_exists($path, $visible) ? $visible[$path] : ($visible[$field] ?? null)) !== null) {
				++$present;
			}
		}
		if ($present > 0 && $present < count($pkFields)) {
			throw new InvalidArgumentException(sprintf(
				"Ambiguous partial primary key on adopted related '%s' (%s).",
				$source->getCollection()->getName(),
				implode(', ', $pkFields),
			));
		}

		return $present === 0;
	}
}
