<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation;

use function array_key_exists;
use function array_push;
use function array_values;
use Closure;
use function count;
use function is_array;
use function is_object;
use function iterator_to_array;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Key;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\PropertySnapshot;
use ON\Data\Query\Result\RecordRepresentation;
use ON\Data\Query\Result\RelationBinding;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RepresentationSchema;
use RuntimeException;
use function spl_object_id;
use function sprintf;
use WeakMap;

/** Single attachment mechanism for writable queries, adoption, manual loads, and post-commit creations. */
final readonly class RepresentationAttacher
{
	private RepresentationAdopter $adopter;

	/** @param Closure(CollectionInterface): CollectionInterface $bindCollection */
	public function __construct(
		private RecordStore $recordStore,
		private RepresentationTracker $tracker,
		private ConversionGateway $gateway,
		Closure $bindCollection,
	) {
		$this->adopter = new RepresentationAdopter($recordStore, $tracker, $gateway, $bindCollection);
	}

	/**
	 * Validate a mapped query batch and prepare its records, relation bindings, and per-DTO
	 * observations without mutating RecordStore or RepresentationTracker.
	 *
	 * @param WeakMap<object, RecordRepresentation> $bindings
	 * @return array{
	 *     records: list<Record>,
	 *     relations: list<array{RelationInterface, RelationBinding, Record}>,
	 *     attachments: list<array{object, RecordRepresentation}>,
	 * }
	 */
	public function prepareQuery(WeakMap $bindings): array
	{
		// Include selected children even when their owner DTO omits the property.
		$views = iterator_to_array($bindings, false);
		$seen = $records = $relations = [];
		for ($i = 0; isset($views[$i]); ++$i) {
			$view = $views[$i];
			$id = spl_object_id($view);
			if (isset($seen[$id])) {
				continue;
			}
			$seen[$id] = true;
			foreach ($view->getSources() as $record) {
				$records[spl_object_id($record)] = $record;
			}
			$schema = $view->getSchema();
			$owner = $view->getRootRecord();
			foreach ($view->getRelations() as $path => $binding) {
				array_push($views, ...$binding->getChildren());
				foreach ($binding->getSteps() as $step) {
					foreach ($step['members'] as $member) {
						$records[spl_object_id($member)] = $member;
					}
				}
				if ($schema->hasRelation($path)) {
					$relations[] = [$schema->getRelation($path)->getDefinition(), $binding, $owner];
				}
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

		return [
			'records' => array_values($records),
			'relations' => $relations,
			'attachments' => $attachments,
		];
	}

	/**
	 * Validate an external representation graph and prepare its identities and
	 * per-DTO observations without mutating RecordStore or RepresentationTracker.
	 *
	 * @return array{keys: list<Key>, attachments: list<array{object, RecordRepresentation}>}
	 */
	public function prepareAdopt(object $dto, RepresentationSchema $schema, ?Key $rootKey = null): array
	{
		$this->recordStore->assertUnlocked();
		$reader = new PropertySnapshot($this->gateway);
		/** @var array<int, RecordRepresentation> $staged */
		$staged = [];
		/** @var list<Key> $keys */
		$keys = [];
		/** @var array<int, array{object, RecordRepresentation}> $attachments */
		$attachments = [];
		$this->prepareAdoptNode($dto, $schema, $reader, $rootKey, $staged, $keys, $attachments);

		return [
			'keys' => $keys,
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
		$resolve = $this->recordStore->getCurrent(...);
		foreach ($attachments as [$dto, $view]) {
			$this->tracker->attach($dto, $view->rebindRecords($resolve));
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
		$relations = $this->prepareRelations(
			$schema,
			$properties,
			function (string $path, array $items) use ($entry, $bindings): ?RelationBinding {
				$binding = $entry->getRelation($path);
				$this->validateMembers($path, $items, $binding, $bindings);

				return $binding;
			},
			fn (object $item, RepresentationSchema $childSchema): ?RecordRepresentation => $this->prepareQueryNode($item, $childSchema, $reader, $bindings, $staged, $attachments),
		);

		$prepared = $entry->withBindings(relations: $relations, defaults: $defaults, outputs: $outputs);
		$staged[$oid] = $prepared;
		$attachments[] = [$dto, $prepared];

		return $prepared;
	}

	/**
	 * @param array<int, RecordRepresentation> $staged
	 * @param list<Key> $keys
	 * @param array<int, array{object, RecordRepresentation}> $attachments
	 */
	private function prepareAdoptNode(
		object $dto,
		RepresentationSchema $schema,
		PropertySnapshot $reader,
		?Key $explicitRootKey,
		array &$staged,
		array &$keys,
		array &$attachments,
	): RecordRepresentation {
		$oid = spl_object_id($dto);
		$existing = $staged[$oid] ?? $this->tracker->getRepresentation($dto);
		$properties = $reader->read($dto, $schema->getGroupedPaths());
		$sources = $this->adopter->resolveSources($schema, $properties, $explicitRootKey, $existing);
		if ($existing !== null) {
			return $existing;
		}

		$fields = $this->adopter->getFieldBindings($schema, $sources);
		$values = array_intersect_key($properties, $fields);
		[$defaults, $outputs] = self::baselines($schema, $sources, $values, $properties);
		foreach ($sources as $source) {
			if (($key = $source->getKey()) !== null) {
				$keys[] = $key;
			}
		}
		$root = $sources[$schema->getRepresentedSourceKey()] ?? throw new RuntimeException("Writable result for '{$schema->getCollectionName()}' has no root source identity.");

		// Adopted graphs can be cyclic. Stage the owner locally before descending.
		if ($schema->getRelations() !== []) {
			$staged[$oid] = new RecordRepresentation($schema, $root, $fields, $sources, $values, [], $defaults, $outputs);
		}

		$relations = $this->prepareRelations(
			$schema,
			$properties,
			null,
			function (object $item, RepresentationSchema $childSchema) use ($reader, &$staged, &$keys, &$attachments): ?RecordRepresentation {
				if ($this->adopter->shouldDeferChild($item, $childSchema, $reader, $staged)) {
					return null;
				}

				return $this->prepareAdoptNode($item, $childSchema, $reader, null, $staged, $keys, $attachments);
			},
		);

		$prepared = new RecordRepresentation($schema, $root, $fields, $sources, $values, $relations, $defaults, $outputs);
		$staged[$oid] = $prepared;
		$attachments[$oid] = [$dto, $prepared];

		return $prepared;
	}

	/**
	 * @param array<array-key, mixed> $properties
	 * @param ?Closure(string, array<array-key, mixed>): ?RelationBinding $validate
	 * @param Closure(object, RepresentationSchema): ?RecordRepresentation $prepareChild
	 * @return array<string, RelationBinding>
	 */
	private function prepareRelations(
		RepresentationSchema $schema,
		array $properties,
		?Closure $validate,
		Closure $prepareChild,
	): array {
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

			$binding = $validate !== null ? $validate($path, $items) : null;
			$childSchema = $relation->getRelatedSchema();
			$members = [];
			$occurrences = [];
			$memberClass = null;
			$trackOccurrences = $many && $relation->getOccurrenceSource() !== null;
			foreach ($items as $item) {
				if (! is_object($item)) {
					continue;
				}
				$childRep = $prepareChild($item, $childSchema);
				if ($childRep === null) {
					continue;
				}
				$memberClass ??= $item::class;
				$childRoot = $childRep->getRootRecord();
				$members[] = $childRoot;
				if ($trackOccurrences && ($occurrence = $childRep->getOccurrence()) !== null) {
					$occurrences[$occurrence->getIdentity()] = [$occurrence, $childRoot];
				}
			}

			$coverage = $validate !== null
				? ($binding?->getCoverage() ?? RelationCoverage::Unknown)
				: ($members !== [] ? ($many ? RelationCoverage::Partial : RelationCoverage::Full) : RelationCoverage::Unknown);
			$context = ['filtered' => $coverage === RelationCoverage::Partial, 'orderSpec' => null];
			if ($relation->getRelationName() !== $path) {
				$context['relationName'] = $relation->getRelationName();
			}
			if ($memberClass !== null) {
				$context['memberClass'] = $memberClass;
			}
			if ($trackOccurrences) {
				$context['occurrences'] = $occurrences;
			}
			$relations[$path] = new RelationBinding($many, $members, $coverage, $context);
		}

		return $relations;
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
}
