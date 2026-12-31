<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation;

use function array_key_exists;
use Closure;
use function count;
use function implode;
use function in_array;
use InvalidArgumentException;
use function is_array;
use function is_object;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\PropertySnapshot;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\ORM\Write\EntityRef;
use ON\Data\ORM\Write\WriteIntent;
use ON\Data\Query\Result\RecordRepresentation;
use ON\Data\Query\Result\RelationBinding;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\FieldNode;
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
		public RecordStore $recordStore,
		public RepresentationTracker $tracker,
		private ConversionGateway $gateway,
		private Closure $bindCollection,
	) {
	}

	/**
	 * @param WeakMap<object, RecordRepresentation> $bindings
	 */
	public function attachQuery(WeakMap $bindings): void
	{
		$reader = new PropertySnapshot($this->gateway);
		foreach ($bindings as $object => $entry) {
			$this->attachGraph($object, $entry->getSchema(), $reader, $bindings);
		}
	}

	/** Adopt an external representation by identity without confirming its values in the store. */
	public function adopt(object $dto, RepresentationSchema $schema, ?Key $rootKey = null): void
	{
		$this->recordStore->assertUnlocked();
		$this->attachGraph($dto, $schema, new PropertySnapshot($this->gateway), explicitRootKey: $rootKey);
	}

	/**
	 * @param array<string, mixed> $confirmedRow Confirmed fields on the record; overrides DTO values in the baseline.
	 * @param array<string, mixed>|null $properties Pre-captured DTO properties (skips live DTO read when supplied).
	 */
	public function prepareRecord(
		object $dto,
		RepresentationSchema $schema,
		Record $record,
		array $confirmedRow = [],
		?PropertySnapshot $reader = null,
		?array $properties = null,
	): RecordRepresentation {
		$properties ??= ($reader ?? new PropertySnapshot($this->gateway))->read($dto, $schema->getGroupedPaths());
		$view = RecordRepresentation::fromRow($schema, $record, $confirmedRow, $properties);

		$previous = $this->tracker->getRepresentation($dto);
		if ($previous !== null && $previous->getRootRecord()->getIdentity() !== $record->getIdentity()) {
			throw new LogicException(sprintf(
				"A tracked object cannot be reassigned from '%s' to '%s'.",
				$previous->getRootRecord()->getKey()?->getDebugString() ?? $previous->getRootRecord()->collection->getName(),
				$record->getKey()?->getDebugString() ?? $record->collection->getName(),
			));
		}

		[$defaults, $outputs] = self::baselines($schema, $view->getSources(), $view->getValues(), $properties);

		return $view->withBindings(defaults: $defaults, outputs: $outputs);
	}

	/**
	 * @param array<int|string, Record> $sources
	 * @param array<string, mixed> $values
	 * @param array<array-key, mixed> $properties
	 * @return array{array<string, mixed>, array<string, array<string, mixed>>}
	 */
	private static function baselines(RepresentationSchema $schema, array $sources, array $values, array $properties): array
	{
		$defaults = $outputs = [];
		foreach ($properties as $path => $value) {
			if (! is_string($path) || array_key_exists($path, $values)) {
				continue;
			}
			if ($schema->hasField($path) || RepresentationTracker::unselectedWritableField($schema, $path, $value) !== null) {
				$defaults[$path] = $value;
			}
		}
		foreach ($schema->getComputedNodes() as $computed) {
			$path = $computed->getPath();
			if (! array_key_exists($path, $values)) {
				if (! array_key_exists($path, $properties)) {
					continue;
				}
				$defaults[$path] = $properties[$path];
			}
			if ($computed->isWritable()) {
				foreach ($computed->getOutputs() as $field) {
					$source = $sources[$field->getSourcePathKey()] ?? null;
					if ($source !== null && ! $source->has($field->getFieldName())) {
						$outputs[$path] = $computed->decompose(array_key_exists($path, $values) ? $values[$path] : $defaults[$path]);

						break;
					}
				}
			}
		}

		return [$defaults, $outputs];
	}

	/** @param WeakMap<object, RecordRepresentation>|null $bindings */
	private function attachGraph(
		object $dto,
		RepresentationSchema $schema,
		PropertySnapshot $reader,
		?WeakMap $bindings = null,
		?Key $explicitRootKey = null,
	): RecordRepresentation {
		$existing = $this->tracker->getRepresentation($dto);
		$properties = $reader->read($dto, $schema->getGroupedPaths());
		$entry = null;
		if ($bindings === null) {
			$sources = $this->adoptedSources($schema, $properties, $explicitRootKey, $existing);
			if ($existing !== null) {
				return $existing;
			}
			$fields = $this->adoptedFieldBindings($schema, $sources);
			$values = array_intersect_key($properties, $fields);
		} else {
			$entry = $bindings[$dto] ?? throw new RuntimeException('Writable result requires a mapped object binding.');
			$this->validateSources($entry, $existing);
			if ($existing !== null) {
				return $existing;
			}
			$sources = $entry->getSources();
			$values = $entry->getValues();
			$fields = $entry->getFields();
			foreach ($values as $path => $value) {
				$node = $schema->find($path);
				if (($node instanceof FieldNode || $node instanceof ComputedNode) && $node->isWritable()
					&& array_key_exists($path, $properties) && $value !== $properties[$path]) {
					throw new RuntimeException("Writable field '{$path}' changed during mapping. Use a reversible field type or writable computation.");
				}
			}
		}
		// Partial computed outputs depend on this fetch, even when the store knows more fields.
		[$defaults, $outputs] = self::baselines($schema, $sources, $values, $properties);
		if ($bindings === null) {
			foreach ($sources as $source) {
				$this->recordStore->ingest($source->collection, [], $source);
			}
		} else {
			$sources = array_map($this->recordStore->getCurrent(...), $sources);
		}
		$root = $sources[$schema->getRepresentedSourceKey()] ?? throw new RuntimeException("Writable result for '{$schema->getCollectionName()}' has no root source identity.");
		$relations = [];
		// Adopted graphs can be cyclic. Publish the owner to the pending tracker before descending.
		if ($bindings === null && $schema->getRelations() !== []) {
			$owner = new RecordRepresentation($schema, $root, $fields, $sources, $values, [], $defaults, $outputs);
			$this->tracker->attach($dto, $owner);
		}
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

			$binding = $entry?->getRelation($path);
			if ($bindings !== null) {
				$this->validateMembers($path, $items, $binding, $bindings);
			}
			$childSchema = $relation->getRelatedSchema();
			$members = [];
			$memberClass = null;
			foreach ($items as $item) {
				if (! is_object($item) || ($bindings === null && $this->deferUnidentifiedChild($item, $childSchema, $reader))) {
					continue;
				}
				$memberClass ??= $item::class;
				$members[] = $this->attachGraph($item, $childSchema, $reader, $bindings)->getRootRecord();
			}

			$coverage = $binding?->getCoverage() ?? RelationCoverage::Unknown;
			if ($bindings === null && $members !== []) {
				$coverage = $many ? RelationCoverage::Partial : RelationCoverage::Full;
			}
			$context = ['filtered' => $coverage === RelationCoverage::Partial, 'orderSpec' => null];
			if ($relation->getRelationName() !== $path) {
				$context['relationName'] = $relation->getRelationName();
			}
			if ($memberClass !== null) {
				$context['memberClass'] = $memberClass;
			}
			if ($many && $relation->getOccurrenceSource() !== null) {
				$context['occurrences'] = $this->tracker->getOccurrences($items);
			}
			$relations[$path] = new RelationBinding($many, $members, $coverage, $context);
		}

		$tracked = $entry !== null
			? $entry->withBindings(relations: $relations, sources: $sources, defaults: $defaults, outputs: $outputs)
			: new RecordRepresentation($schema, $root, $fields, $sources, $values, $relations, $defaults, $outputs);
		$this->tracker->attach($dto, $tracked);

		return $tracked;
	}

	private function validateSources(RecordRepresentation $entry, ?RecordRepresentation $existing): void
	{
		$schema = $entry->getSchema();
		if ($entry->getSource($schema->getRepresentedSourceKey()) !== $entry->getRootRecord()) {
			throw new RuntimeException("Writable result for '{$schema->getCollectionName()}' has no root source identity.");
		}
		foreach ($schema->getSources() as $source) {
			$key = $source->getPathKey();
			$record = $entry->getSource($key);
			if ($record !== null && ($record->collection !== $source->getCollection() || ! $this->recordStore->contains($record))) {
				throw new RuntimeException("Writable source '{$key}' must identify a managed record of the selected collection.");
			}
			if ($existing !== null && $existing->getSource($key)?->getIdentity() !== $record?->getIdentity()) {
				throw new RuntimeException("A tracked object cannot represent different fetched sources for '{$schema->getCollectionName()}'.");
			}
		}
	}

	/**
	 * Constructors may reorder objects. Match each occurrence by its RecordRepresentation before tracking it.
	 *
	 * @param array<array-key, mixed> $items
	 * @param WeakMap<object, RecordRepresentation> $bindings
	 */
	private function validateMembers(string $path, array $items, ?RelationBinding $binding, WeakMap $bindings): void
	{
		$expected = $binding?->getChildren() ?? [];
		if (count($items) !== count($expected)) {
			throw new RuntimeException("Writable relation '{$path}' must retain all mapped items.");
		}
		$remaining = [];
		foreach ($expected as $child) {
			$key = spl_object_id($child);
			$remaining[$key] = ($remaining[$key] ?? 0) + 1;
		}
		foreach ($items as $item) {
			if (! is_object($item) || ! isset($bindings[$item])) {
				throw new RuntimeException("Writable relation '{$path}' must retain each mapped object exactly once.");
			}
			$key = spl_object_id($bindings[$item]);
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
	private function adoptedSources(RepresentationSchema $schema, array $properties, ?Key $explicitRootKey, ?RecordRepresentation $existing): array
	{
		if ($existing !== null) {
			$root = $schema->getSource($schema->getRepresentedPath());
			if ($root !== null) {
				$collection = ($this->bindCollection)($root->getCollection());
				$identity = $this->adoptedRootKey($root, $properties, $explicitRootKey);
				$candidateKey = $collection->getKeyFromRecord($identity);
				$existingRoot = $existing->getRootRecord();
				if ($existingRoot->collection !== $collection
					|| ($existingRoot->hasKey() && ! $existingRoot->getKey()->equals($candidateKey))) {
					throw new InvalidArgumentException(sprintf(
						"Cannot re-adopt '%s' with conflicting identity %s (already tracked as %s).",
						$collection->getName(),
						$candidateKey->getDebugString(),
						$existingRoot->getKey()?->getDebugString() ?? $existingRoot->collection->getName(),
					));
				}
			}

			return $existing->getSources();
		}

		$records = $observations = $seen = [];
		foreach ($schema->getSources() as $source) {
			$record = $this->bindAdopted($source, $properties, $explicitRootKey);
			if ($record === null) {
				continue;
			}
			$recordId = $record->getIdentity();
			$records[$source->getPathKey()] = $observations[$recordId] ??= $record;
			foreach ($source->getFields() as $field) {
				$path = $field->getPath();
				if (! array_key_exists($path, $properties)) {
					continue;
				}
				$name = $field->getFieldName();
				$previous = $seen[$recordId][$name] ?? null;
				if ($previous !== null && $previous['value'] !== $properties[$path]) {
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

		$identity = $collection->getKeyFromRecord($key);

		return $this->recordStore->find($identity) ?? new Record($collection, $identity);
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
			$expected = $explicitRootKey->getValues();
			foreach ($source->getFields() as $field) {
				$path = $field->getPath();
				$fieldName = $field->getFieldName();
				if (! isset($visible[$path], $expected[$fieldName])) {
					continue;
				}
				$leaf = LeafNodeResolution::fromField($source->getCollection()->getFields()->get($fieldName));
				$value = $this->gateway->to(PhpRepresentation::class, $visible[$path], StorageRepresentation::class, $leaf);
				if ($value !== $expected[$fieldName]) {
					throw new InvalidArgumentException(sprintf(
						"Conflicting identity on adopt('%s'): DTO path '%s' disagrees with explicit key field '%s'.",
						$collectionName,
						$path,
						$fieldName,
					));
				}
			}

			return $expected;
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
			$key[$name] = $this->gateway->to(
				PhpRepresentation::class,
				$visible[$path],
				StorageRepresentation::class,
				LeafNodeResolution::fromField(
					$collection->getFields()->get($name),
				)
			);
		}

		return $key;
	}

	/** Defer new adopted children with no populated PK; reject partially populated composite PKs immediately. */
	private function deferUnidentifiedChild(object $child, RepresentationSchema $childSchema, PropertySnapshot $reader): bool
	{
		if ($this->tracker->getRepresentation($child) !== null) {
			return false;
		}
		if ($child instanceof Record || $child instanceof EntityRef || $child instanceof WriteIntent) {
			return true;
		}
		$source = $childSchema->getSource($childSchema->getRepresentedPath());
		if ($source === null || ! $source->getCollection()->hasPrimaryKey()) {
			return false;
		}
		$visible = $reader->read($child, $childSchema->getGroupedPaths());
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

	/**
	 * @param array<int|string, Record> $sources
	 * @return array<string, FieldNode>
	 */
	private function adoptedFieldBindings(RepresentationSchema $schema, array $sources): array
	{
		$bindings = [];
		foreach ($schema->getFields(public: true) as $path => $field) {
			$source = $sources[$field->getSourcePathKey()] ?? null;
			if (
				$source !== null
				&& $source->collection->hasPrimaryKey()
				&& in_array($field->getFieldName(), $source->collection->getPrimaryKey(), true)
			) {
				$bindings[$path] = $field;
			}
		}

		return $bindings;
	}
}
