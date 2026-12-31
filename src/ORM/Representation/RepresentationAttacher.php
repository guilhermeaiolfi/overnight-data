<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation;

use function array_key_exists;
use function array_map;
use function array_push;
use function array_values;
use Closure;
use function count;
use function implode;
use function in_array;
use InvalidArgumentException;
use function is_array;
use function is_object;
use function iterator_to_array;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\PropertySnapshot;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\ORM\Relation\RelationNavigator;
use ON\Data\ORM\Write\EntityRef;
use ON\Data\ORM\Write\WriteIntent;
use ON\Data\Query\Result\RecordRepresentation;
use ON\Data\Query\Result\RelationBinding;
use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RelationNode;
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
	 * Validate a mapped query batch and prepare its records, slices, and per-DTO
	 * observations without mutating RecordStore or RepresentationTracker.
	 *
	 * @param WeakMap<object, RecordRepresentation> $bindings
	 * @return array{
	 *     records: list<Record>,
	 *     slices: list<array{slice: RecordSlice, coverage: RelationCoverage, members: list<Record>}>,
	 *     attachments: list<array{object, RecordRepresentation}>,
	 * }
	 */
	public function prepareQuery(WeakMap $bindings): array
	{
		// Include selected children even when their owner DTO omits the property.
		$views = iterator_to_array($bindings, false);
		$seen = $records = $batchByIdentity = $relationBindings = [];
		for ($i = 0; isset($views[$i]); ++$i) {
			$view = $views[$i];
			$id = spl_object_id($view);
			if (isset($seen[$id])) {
				continue;
			}
			$seen[$id] = true;
			foreach ($view->getSources() as $record) {
				$this->collectRecord($record, $records, $batchByIdentity);
			}
			$schema = $view->getSchema();
			$owner = $view->getRootRecord();
			foreach ($view->getRelations() as $path => $binding) {
				array_push($views, ...$binding->getChildren());
				foreach ($binding->getSteps() as $step) {
					foreach ($step['members'] as $member) {
						$this->collectRecord($member, $records, $batchByIdentity);
					}
				}
				if (! $schema->hasRelation($path)) {
					continue;
				}
				$relationBindings[] = [$schema->getRelation($path)->getDefinition(), $binding, $owner];
			}
		}

		$reader = new PropertySnapshot($this->gateway);
		/** @var array<int, RecordRepresentation> $staged */
		$staged = [];
		/** @var list<array{object, RecordRepresentation}> $attachments */
		$attachments = [];
		foreach ($bindings as $object => $entry) {
			$this->prepareQueryNode($object, $entry->getSchema(), $reader, $bindings, $staged, $attachments);
		}

		$slices = [];
		foreach ($relationBindings as [$relation, $binding, $owner]) {
			array_push(
				$slices,
				...RelationNavigator::collectSlices($relation, $binding, $this->recordStore, $owner, $this->bindCollection, $batchByIdentity),
			);
		}

		return [
			'records' => array_values($records),
			'slices' => $slices,
			'attachments' => $attachments,
		];
	}

	/**
	 * Validate an external representation graph and prepare its identities and
	 * per-DTO observations without mutating RecordStore or RepresentationTracker.
	 *
	 * @return array{records: list<Record>, attachments: list<array{object, RecordRepresentation}>}
	 */
	public function prepareAdopt(object $dto, RepresentationSchema $schema, ?Key $rootKey = null): array
	{
		$this->recordStore->assertUnlocked();
		$reader = new PropertySnapshot($this->gateway);
		/** @var array<int, RecordRepresentation> $staged */
		$staged = [];
		/** @var array<int, Record> $records */
		$records = [];
		/** @var array<int, array{object, RecordRepresentation}> $attachments */
		$attachments = [];
		$this->prepareAdoptNode($dto, $schema, $reader, $rootKey, $staged, $records, $attachments);

		return [
			'records' => array_values($records),
			'attachments' => array_values($attachments),
		];
	}

	/**
	 * Rebind prepared representations to canonical store records and register them.
	 * Performs no mapping, user callbacks, or validation.
	 *
	 * @param list<array{object, RecordRepresentation}> $attachments
	 */
	public function attachPrepared(array $attachments): void
	{
		foreach ($attachments as [$dto, $view]) {
			$sources = array_map($this->recordStore->getCurrent(...), $view->getSources());
			$rebound = null;
			foreach ($view->getRelations() as $path => $binding) {
				$members = array_map($this->recordStore->getCurrent(...), $binding->getMembers());
				$observation = $binding->getObservation();
				$occurrencesChanged = false;
				if (isset($observation['occurrences'])) {
					$occurrences = [];
					foreach ($observation['occurrences'] as [$occurrence, $target]) {
						$currentOccurrence = $this->recordStore->getCurrent($occurrence);
						$currentTarget = $this->recordStore->getCurrent($target);
						if ($currentOccurrence !== $occurrence || $currentTarget !== $target) {
							$occurrencesChanged = true;
						}
						$occurrences[$currentOccurrence->getIdentity()] = [$currentOccurrence, $currentTarget];
					}
					if ($occurrencesChanged) {
						$observation['occurrences'] = $occurrences;
					}
				}
				if ($members !== $binding->getMembers() || $occurrencesChanged) {
					$observation['members'] = $members;
					$rebound ??= $view->getRelations();
					$rebound[$path] = RelationBinding::fromObservation($observation);
				}
			}

			$this->tracker->attach($dto, $view->withBindings(relations: $rebound, sources: $sources));
		}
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

	/**
	 * @param array<int, Record> $records
	 * @param array<int|string, Record> $batchByIdentity
	 */
	private function collectRecord(Record $record, array &$records, array &$batchByIdentity): void
	{
		if (! $record->hasKey()) {
			return;
		}
		($this->bindCollection)($record->collection);
		$oid = spl_object_id($record);
		if (isset($records[$oid])) {
			return;
		}
		$records[$oid] = $record;
		$identity = $record->getIdentity();
		$batchByIdentity[$identity] = isset($batchByIdentity[$identity])
			? $batchByIdentity[$identity]->withValues($record->getFields())
			: $record;
	}

	/**
	 * @param WeakMap<object, RecordRepresentation> $bindings
	 * @param array<int, RecordRepresentation> $staged
	 * @param list<array{object, RecordRepresentation}> $attachments
	 */
	private function prepareQueryNode(
		object $dto,
		RepresentationSchema $schema,
		PropertySnapshot $reader,
		WeakMap $bindings,
		array &$staged,
		array &$attachments,
	): RecordRepresentation {
		$oid = spl_object_id($dto);
		if (isset($staged[$oid])) {
			return $staged[$oid];
		}

		$existing = $this->tracker->getRepresentation($dto);
		$entry = $bindings[$dto] ?? throw new RuntimeException('Writable result requires a mapped object binding.');
		$this->validateQuerySources($entry, $existing);
		if ($existing !== null) {
			return $staged[$oid] = $existing;
		}

		$properties = $reader->read($dto, $schema->getGroupedPaths());
		$sources = $entry->getSources();
		$values = $entry->getValues();
		foreach ($values as $path => $value) {
			$node = $schema->find($path);
			if (($node instanceof FieldNode || $node instanceof ComputedNode) && $node->isWritable()
				&& array_key_exists($path, $properties) && $value !== $properties[$path]) {
				throw new RuntimeException("Writable field '{$path}' changed during mapping. Use a reversible field type or writable computation.");
			}
		}

		// Partial computed outputs depend on this fetch, even when the store knows more fields.
		[$defaults, $outputs] = self::baselines($schema, $sources, $values, $properties);
		$relations = [];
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

			$binding = $entry->getRelation($path);
			$this->validateMembers($path, $items, $binding, $bindings);
			$childSchema = $relation->getRelatedSchema();
			$members = [];
			$occurrences = [];
			$memberClass = null;
			$trackOccurrences = $many && $relation->getOccurrenceSource() !== null;
			foreach ($items as $item) {
				if (! is_object($item)) {
					continue;
				}
				$memberClass ??= $item::class;
				$childRep = $this->prepareQueryNode($item, $childSchema, $reader, $bindings, $staged, $attachments);
				$childRoot = $childRep->getRootRecord();
				$members[] = $childRoot;
				if ($trackOccurrences && ($occurrence = $childRep->getOccurrence()) !== null) {
					$occurrences[$occurrence->getIdentity()] = [$occurrence, $childRoot];
				}
			}

			$coverage = $binding?->getCoverage() ?? RelationCoverage::Unknown;
			$relations[$path] = self::buildRelationBinding($relation, $members, $occurrences, $memberClass, $coverage);
		}

		$prepared = $entry->withBindings(relations: $relations, defaults: $defaults, outputs: $outputs);
		$staged[$oid] = $prepared;
		$attachments[] = [$dto, $prepared];

		return $prepared;
	}

	/**
	 * @param array<int, RecordRepresentation> $staged
	 * @param array<int, Record> $records
	 * @param array<int, array{object, RecordRepresentation}> $attachments
	 */
	private function prepareAdoptNode(
		object $dto,
		RepresentationSchema $schema,
		PropertySnapshot $reader,
		?Key $explicitRootKey,
		array &$staged,
		array &$records,
		array &$attachments,
	): RecordRepresentation {
		$oid = spl_object_id($dto);
		$existing = $staged[$oid] ?? $this->tracker->getRepresentation($dto);
		$properties = $reader->read($dto, $schema->getGroupedPaths());
		$sources = $this->adoptedSources($schema, $properties, $explicitRootKey, $existing);
		if ($existing !== null) {
			return $existing;
		}

		$fields = $this->adoptedFieldBindings($schema, $sources);
		$values = array_intersect_key($properties, $fields);
		[$defaults, $outputs] = self::baselines($schema, $sources, $values, $properties);
		foreach ($sources as $source) {
			$records[spl_object_id($source)] = $source;
		}
		$root = $sources[$schema->getRepresentedSourceKey()] ?? throw new RuntimeException("Writable result for '{$schema->getCollectionName()}' has no root source identity.");

		// Adopted graphs can be cyclic. Stage the owner locally before descending.
		if ($schema->getRelations() !== []) {
			$staged[$oid] = new RecordRepresentation($schema, $root, $fields, $sources, $values, [], $defaults, $outputs);
		}

		$relations = [];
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

			$childSchema = $relation->getRelatedSchema();
			$members = [];
			$occurrences = [];
			$memberClass = null;
			$trackOccurrences = $many && $relation->getOccurrenceSource() !== null;
			foreach ($items as $item) {
				if (! is_object($item) || $this->deferUnidentifiedChild($item, $childSchema, $reader, $staged)) {
					continue;
				}
				$memberClass ??= $item::class;
				$childRep = $this->prepareAdoptNode($item, $childSchema, $reader, null, $staged, $records, $attachments);
				$childRoot = $childRep->getRootRecord();
				$members[] = $childRoot;
				if ($trackOccurrences && ($occurrence = $childRep->getOccurrence()) !== null) {
					$occurrences[$occurrence->getIdentity()] = [$occurrence, $childRoot];
				}
			}

			$coverage = $members !== [] ? ($many ? RelationCoverage::Partial : RelationCoverage::Full) : RelationCoverage::Unknown;
			$relations[$path] = self::buildRelationBinding($relation, $members, $occurrences, $memberClass, $coverage);
		}

		$prepared = new RecordRepresentation($schema, $root, $fields, $sources, $values, $relations, $defaults, $outputs);
		$staged[$oid] = $prepared;
		$attachments[$oid] = [$dto, $prepared];

		return $prepared;
	}

	/**
	 * @param list<Record> $members
	 * @param array<array-key, array{Record, Record}> $occurrences
	 */
	private static function buildRelationBinding(
		RelationNode $relation,
		array $members,
		array $occurrences,
		?string $memberClass,
		RelationCoverage $coverage,
	): RelationBinding {
		$many = $relation->isMany();
		$context = ['filtered' => $coverage === RelationCoverage::Partial, 'orderSpec' => null];
		if ($relation->getRelationName() !== $relation->getPath()) {
			$context['relationName'] = $relation->getRelationName();
		}
		if ($memberClass !== null) {
			$context['memberClass'] = $memberClass;
		}
		if ($many && $relation->getOccurrenceSource() !== null) {
			$context['occurrences'] = $occurrences;
		}

		return new RelationBinding($many, $members, $coverage, $context);
	}

	private function validateQuerySources(RecordRepresentation $entry, ?RecordRepresentation $existing): void
	{
		$schema = $entry->getSchema();
		if ($entry->getSource($schema->getRepresentedSourceKey()) !== $entry->getRootRecord()) {
			throw new RuntimeException("Writable result for '{$schema->getCollectionName()}' has no root source identity.");
		}
		foreach ($schema->getSources() as $source) {
			$key = $source->getPathKey();
			$record = $entry->getSource($key);
			if ($record !== null && ($record->collection !== $source->getCollection() || ! $record->hasKey())) {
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

	/**
	 * Defer new adopted children with no populated PK; reject partially populated composite PKs immediately.
	 *
	 * @param array<int, RecordRepresentation> $staged
	 */
	private function deferUnidentifiedChild(object $child, RepresentationSchema $childSchema, PropertySnapshot $reader, array $staged): bool
	{
		if (isset($staged[spl_object_id($child)]) || $this->tracker->getRepresentation($child) !== null) {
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
