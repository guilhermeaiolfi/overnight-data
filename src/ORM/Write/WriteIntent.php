<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

use function array_is_list;
use function array_key_exists;
use function array_replace;
use function count;
use function explode;
use function get_object_vars;
use InvalidArgumentException;
use function is_array;
use function is_object;
use function json_encode;
use const JSON_THROW_ON_ERROR;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationTarget;
use ON\Data\Key;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\PropertySnapshot;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Relation\RelationMetadataResolver;
use ON\Data\ORM\Support\FieldValues;
use ON\Data\ORM\Sync\CreatedDto;
use ON\Data\ORM\Sync\Synchronizer;
use ON\Data\Query\Result\RecordRepresentation;
use ON\Data\Record\Record;
use ON\Data\Record\ValueRef;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\RelationNode;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\ValueNodeInterface;
use function sprintf;
use stdClass;
use Throwable;
use function var_export;

/**
 * Lightweight fluent intent builder returned by $session->create() and $session->update().
 * - Lets callers reference a pending creation in relation()->attach($intent) BEFORE it has a PK (via ValueRef);
 * - Validates identity strictly (conflicts between data PK and ->identity(), or repeated mismatched ->identity(), fail and invalidate the intent);
 * - An update without a PK or ->identity() is preserved and fails explicitly during flush() before any SQL;
 * - Supports flat mapping via RepresentationSchema::sourcePath (update($path, $key) / create($path)) without writing related fields onto the root.
 */
final class WriteIntent
{
	private ?RepresentationSchema $schema = null;
	private ?stdClass $arrayRelations = null;
	private ?Key $resolvedKey = null;
	/** @var array<string, mixed> PHP components already converted when accepting the intent. */
	private array $identityInputs = [];
	private bool $invalidated = false;
	private bool $inFlight = false;
	private bool $committed = false;

	/** @var list<array{path: string, op: 'create'|'update', key: Key|array<string, mixed>|int|string|float|bool|null}> */
	private array $relatedPaths = [];

	/**
	 * @param array<string, mixed>|object $data
	 */
	public function __construct(
		private readonly Session $session,
		private readonly CollectionInterface $collection,
		private readonly ChangeOperation $operation,
		private readonly array|object $data,
		private ?Record $record,
		private readonly ConversionGateway $gateway,
		?RepresentationSchema $schema = null,
		?Key $initialKey = null,
		private readonly ?RecordRepresentation $tracked = null,
	) {
		$this->resolvedKey = $initialKey;
		if ($schema !== null) {
			$this->withSchema($schema);
		} elseif (is_array($this->data)) {
			$this->arrayRelations = $this->adaptArrayRelations($this->data, $this->collection, null);
		}

		if ($tracked === null && $initialKey === null && (is_array($data) || $operation === ChangeOperation::Update)) {
			$this->resolvedKey = $this->dataKey();
			if ($operation === ChangeOperation::Update && $this->resolvedKey !== null) {
				$this->identity($this->resolvedKey);
			}
		}
	}

	private function dataKey(): ?Key
	{
		$values = $this->extractRootValues(new PropertySnapshot($this->gateway));
		$key = $this->extractPrimaryKeyFromValues($this->collection, $values);

		if ($key === null) {
			return null;
		}
		$this->identityInputs = array_combine($this->collection->getPrimaryKey(), $key);

		return $this->session->normalizeKey($this->collection, $key);
	}

	/**
	 * Set a single (10), composite (['tenant_id' => 1, 'id' => 10]), or Key identity.
	 * Immediately rejects any mismatch against a key already present in the data or an earlier call,
	 * removing/invalidating the intent and dependents of a canceled creation.
	 *
	 * @param Key|array<string, mixed>|int|string|float|bool $identity
	 */
	public function identity(Key|array|int|string|float|bool $identity): self
	{
		$this->assertMutable();
		if ($identity instanceof Key && $identity->getCollection() !== $this->collection) {
			$this->invalidate();
		}
		$key = $this->session->normalizeKey($this->collection, $identity);

		$currentKey = $this->resolvedKey;
		if ($currentKey === null && $this->operation === ChangeOperation::Create) {
			$currentKey = $this->dataKey();
		}
		if ($currentKey !== null && ! $currentKey->equals($key)) {
			$this->invalidate();

			throw new InvalidArgumentException(sprintf(
				"Conflicting identity on '%s': existing key %s disagrees with identity(%s).",
				$this->collection->getName(),
				json_encode($currentKey->getValues(), JSON_THROW_ON_ERROR),
				json_encode($key->getValues(), JSON_THROW_ON_ERROR),
			));
		}

		if ($this->operation === ChangeOperation::Update) {
			try {
				$record = $this->session->recordStore->identify($key);
			} catch (Throwable $e) {
				$this->invalidate();

				throw $e;
			}
			$this->resolvedKey = $key;
			$this->record = $record;
			$this->session->indexPendingObject($this);

			return $this;
		}

		$this->resolvedKey = $key;

		return $this;
	}

	/** Apply write mapping and validation via RepresentationSchema. */
	public function withSchema(RepresentationSchema $schema): self
	{
		$this->assertMutable();
		$schemaRoot = $schema->getCollection();
		if ($schemaRoot !== $this->collection) {
			$this->invalidate();

			throw new InvalidArgumentException(sprintf(
				"RepresentationSchema root collection '%s' does not match WriteIntent collection '%s'.",
				$schemaRoot->getName(),
				$this->collection->getName(),
			));
		}

		try {
			$schema->assertWritable();
			$this->session->bindCollection($schemaRoot);
			if (is_array($this->data)) {
				$this->arrayRelations = $this->adaptArrayRelations($this->data, $this->collection, $schema);
			}
		} catch (Throwable $e) {
			$this->invalidate();

			throw $e;
		}
		$this->schema = $schema;

		return $this;
	}

	/**
	 * Flat related update path (e.g. $intent->update('company', 5) with RepresentationSchema::sourcePath).
	 *
	 * @param Key|array<string, mixed>|int|string|float|bool|null $key
	 */
	public function update(string $path, Key|array|int|string|float|bool|null $key = null): self
	{
		$this->assertMutable();
		$this->relatedPaths[] = ['path' => $path, 'op' => 'update', 'key' => $key];

		return $this;
	}

	/** Flat related creation path (e.g. $intent->create('company') with RepresentationSchema::sourcePath). */
	public function create(string $path): self
	{
		$this->assertMutable();
		$this->relatedPaths[] = ['path' => $path, 'op' => 'create', 'key' => null];

		return $this;
	}

	public function isInvalidated(): bool
	{
		return $this->invalidated;
	}

	public function hasKey(): bool
	{
		return ! $this->invalidated && $this->record !== null && $this->record->hasKey();
	}

	public function getKey(): ?Key
	{
		return $this->getInternalRecord()->getKey();
	}

	/** Reference a logical field before its INSERT result is known. */
	public function ref(string $field): ValueRef
	{
		if (! $this->collection->hasField($field)) {
			throw new InvalidArgumentException("Unknown field '{$this->collection->getName()}.{$field}'.");
		}

		return $this->getInternalRecord()->ref($field);
	}

	/** @internal */
	public function getOwnerSession(): Session
	{
		return $this->session;
	}

	/** @internal */
	public function getTargetObject(): ?object
	{
		if ($this->invalidated) {
			return null;
		}

		return is_object($this->data) ? $this->data : $this->arrayRelations;
	}

	/** @internal */
	public function getTargetCollection(): CollectionInterface
	{
		return $this->collection;
	}

	/** @internal */
	public function getTargetSchema(): ?RepresentationSchema
	{
		return $this->schema;
	}

	/** @internal */
	public function getOperation(): ChangeOperation
	{
		return $this->operation;
	}

	/** @internal */
	public function isTrackedDtoUpdate(): bool
	{
		return $this->tracked !== null;
	}

	/** @internal */
	public function isPending(): bool
	{
		return ! $this->inFlight && ! $this->invalidated && ! $this->committed;
	}

	/** @internal */
	public function hasRecord(): bool
	{
		return ! $this->invalidated && $this->record !== null;
	}

	/**
	 * @internal Extract scalar fields of the root collection for pre-SQL inspection (e.g. unique key checks).
	 * @return array<string, mixed>
	 */
	public function getRootScalarValues(PropertySnapshot $reader): array
	{
		if ($this->invalidated) {
			return [];
		}

		$values = $this->extractRootValues($reader);
		$known = [];
		foreach ($this->identityInputs as $field => $input) {
			if ($this->resolvedKey !== null && ($values[$field] ?? null) === $input) {
				$known[$field] = $this->resolvedKey->getFieldValue($field);
			}
		}

		return FieldValues::fromPhp($this->collection, $values, $this->gateway, $known);
	}

	/** @internal */
	public function getInternalRecord(): Record
	{
		$this->assertValid();
		if ($this->record === null) {
			throw new InvalidArgumentException(
				"Update intent on '{$this->collection->getName()}' requires identity() before referencing the entity.",
			);
		}

		return $this->session->recordStore->getCurrent($this->record);
	}

	/**
	 * @internal Return the tracked DTO for scalar inclusion in the single participation rule
	 * when this WriteIntent is a valid update($trackedDto).
	 */
	public function getExplicitTrackedDto(): ?object
	{
		if ($this->invalidated || $this->operation !== ChangeOperation::Update || $this->tracked === null || ! is_object($this->data)) {
			return null;
		}

		return $this->data;
	}

	/**
	 * @internal Return the DTO of a valid creation for post-commit attachment (never leaks if invalidated).
	 */
	public function getCreatedDtoAttachment(): ?CreatedDto
	{
		if ($this->invalidated || $this->operation !== ChangeOperation::Create || ! is_object($this->data) || $this->record === null) {
			return null;
		}

		return new CreatedDto(
			$this->data,
			$this->record,
			$this->schema ?? $this->session->defaultSchemaFor($this->collection),
		);
	}

	/**
	 * @internal Apply current data/DTO directly onto the ChangeSets being built by Synchronizer
	 * (without intermediate arrays).
	 */
	public function applyToSync(Synchronizer $sync, PropertySnapshot $reader, ?array $rootValues = null): void
	{
		if ($this->invalidated) {
			return;
		}

		if ($this->operation === ChangeOperation::Create) {
			$record = $this->record ?? throw new LogicException("Create intent on '{$this->collection->getName()}' lacks a Record.");
			$rootValues ??= $this->getRootScalarValues($reader);
			if ($this->resolvedKey !== null) {
				foreach ($this->resolvedKey->getValues() as $pkCol => $pkVal) {
					if (array_key_exists($pkCol, $rootValues) && $rootValues[$pkCol] !== null && $rootValues[$pkCol] !== $pkVal) {
						throw new InvalidArgumentException(sprintf(
							"Conflicting identity on '%s.%s': data has %s but identity() set %s.",
							$this->collection->getName(),
							$pkCol,
							var_export($rootValues[$pkCol], true),
							var_export($pkVal, true),
						));
					}
					$rootValues[$pkCol] = $pkVal;
				}
			}
			$sync->ensureCreate($record);
			foreach ($rootValues as $col => $val) {
				$sync->applyScalar($record, ChangeOperation::Create, $col, $val);
			}
		} elseif ($this->operation === ChangeOperation::Update) {
			if ($this->resolvedKey === null || $this->record === null) {
				throw new InvalidArgumentException(
					"Update intent on '{$this->collection->getName()}' has no identity; call ->identity(...) before flush().",
				);
			}

			// When $this->tracked !== null, all scalar diffs (including ignored DTOs with explicit update)
			// flow exclusively through Synchronizer's DTO pass, preserving pre-SQL conflict detection.
			if ($this->tracked === null) {
				$isOrderedPatch = is_array($this->data);
				$rootValues ??= $this->getRootScalarValues($reader);
				foreach ($this->resolvedKey->getValues() as $pkCol => $pkVal) {
					if (array_key_exists($pkCol, $rootValues)) {
						if ($rootValues[$pkCol] !== $pkVal) {
							throw new LogicException(sprintf(
								"Cannot modify primary key column '%s.%s' on an existing Record.",
								$this->collection->getName(),
								$pkCol,
							));
						}
						unset($rootValues[$pkCol]);
					}
				}
				foreach ($rootValues as $col => $val) {
					$sync->applyScalar(
						$this->record,
						ChangeOperation::Update,
						$col,
						$val,
						allowOrderedPatchOverwrite: $isOrderedPatch,
					);
				}
			}
		}

		// Materialize flat related paths via RepresentationSchema::sourcePath (never silence invalid paths).
		$isOrderedPatch = is_array($this->data);
		foreach ($this->relatedPaths as $entry) {
			$path = $entry['path'];
			$segments = explode('.', $path);
			if ($entry['op'] === 'create' && count($segments) !== 1) {
				throw new InvalidArgumentException(
					"Related path create('{$path}') requires a direct relation to '{$this->collection->getName()}'.",
				);
			}
			if ($this->schema === null) {
				throw new InvalidArgumentException(
					"Related path '{$path}' on '{$this->collection->getName()}' requires a writable RepresentationSchema.",
				);
			}

			$relFields = $this->extractValuesForSourcePath($segments, $reader);
			if ($relFields['collection'] === null) {
				throw new InvalidArgumentException(
					"Unknown or unmapped related sourcePath '{$path}' in RepresentationSchema for '{$this->collection->getName()}'.",
				);
			}

			$relColDef = $this->session->bindCollection($relFields['collection']);
			$relValues = FieldValues::fromPhp($relColDef, $relFields['values'], $this->gateway);

			if ($entry['op'] === 'update') {
				$relKeyRaw = $entry['key'] ?? $this->extractPrimaryKeyFromValues($relColDef, $relValues);
				if ($relKeyRaw === null) {
					throw new InvalidArgumentException(
						"Related path update('{$path}') requires an identity key (argument or PK field in projection).",
					);
				}
				$relKey = isset($entry['key']) ? $this->session->normalizeKey($relColDef, $relKeyRaw) : $relColDef->getKey($relKeyRaw);
				foreach ($relKey->getValues() as $pkCol => $pkVal) {
					if (array_key_exists($pkCol, $relValues)) {
						if ($relValues[$pkCol] !== $pkVal) {
							throw new LogicException(sprintf(
								"Cannot modify primary key column '%s.%s' on an existing Record.",
								$relColDef->getName(),
								$pkCol,
							));
						}
						unset($relValues[$pkCol]);
					}
				}
				if ($relValues !== []) {
					$relRec = $this->session->recordStore->find($relKey)
						?? $sync->reference($relKey);
					foreach ($relValues as $col => $val) {
						$sync->applyScalar(
							$relRec,
							ChangeOperation::Update,
							$col,
							$val,
							allowOrderedPatchOverwrite: $isOrderedPatch,
						);
					}
				}

				continue;
			}

			// op === 'create'
			$newRelRec = new Record($relColDef);
			$sync->ensureCreate($newRelRec);
			foreach ($relValues as $col => $val) {
				$sync->applyScalar($newRelRec, ChangeOperation::Create, $col, $val);
			}
			if ($this->record !== null) {
				$sync->queueRelation($this->record, new RelationLink($segments[0], 'link', $newRelRec, Origin::User));
			}
		}
	}

	/** @internal */
	public function markInFlight(bool $inFlight): void
	{
		$this->inFlight = $inFlight;
	}

	/** @internal */
	public function markCommitted(?Record $result = null): void
	{
		$this->inFlight = false;
		$this->committed = true;
		$this->record = $result ?? $this->record;
	}

	private function invalidate(): void
	{
		$canceledCreatedRecord = $this->operation === ChangeOperation::Create ? $this->record : null;
		$this->invalidated = true;
		$this->record = null;
		$this->session->cancelPendingIntent($this, $canceledCreatedRecord);
	}

	private function assertValid(): void
	{
		if ($this->invalidated) {
			throw new InvalidArgumentException(
				"WriteIntent on '{$this->collection->getName()}' was invalidated and cannot be used.",
			);
		}
	}

	private function assertMutable(): void
	{
		$this->assertValid();
		if ($this->inFlight || $this->committed) {
			throw new LogicException(
				"Cannot modify WriteIntent on '{$this->collection->getName()}' after it has been captured for flush or committed.",
			);
		}
	}

	/** @return array<string, mixed> */
	private function extractRootValues(PropertySnapshot $reader): array
	{
		$raw = $reader->read($this->data, $this->schema?->getGroupedPaths() ?? []);
		if ($this->arrayRelations !== null) {
			foreach (get_object_vars($this->arrayRelations) as $path => $_) {
				unset($raw[$path]);
			}
		}
		if ($this->schema === null) {
			if (is_object($this->data)) {
				$scalarRaw = [];
				foreach ($raw as $prop => $val) {
					$propName = (string) $prop;
					if (
						$this->collection->hasRelation($propName)
						&& ! $this->collection->hasField($propName)
					) {
						continue;
					}
					$scalarRaw[$propName] = $val;
				}
				$raw = $scalarRaw;
			}

			return $raw;
		}

		return FieldValues::collect($this->schema->getAssignments($raw));
	}

	/**
	 * Adapts relation properties for DTO discovery while leaving root scalars in their original array.
	 *
	 * @param array<string, mixed> $data
	 */
	private function adaptArrayRelations(
		array $data,
		CollectionInterface $collection,
		?RepresentationSchema $schema,
	): ?stdClass {
		$nodes = $schema?->getNodes(includeImplicit: true) ?? [];
		$relations = [];
		foreach ($data as $key => $value) {
			$path = (string) $key;
			$node = $nodes[$path] ?? null;
			if ($node instanceof ValueNodeInterface) {
				if ($node instanceof ObjectNode) {
					$node->assertShape($value);
				}

				continue;
			}

			$mapping = $node instanceof RelationNode ? $node : null;
			if ($mapping === null && $collection->hasField($path)) {
				if ($schema !== null) {
					throw new InvalidArgumentException("Field '{$collection->getName()}.{$path}' is outside the write projection.");
				}

				continue;
			}
			$relation = $mapping?->getDefinition() ?? ($collection->hasRelation($path) ? $collection->getRelation($path) : null);
			if ($relation === null) {
				throw new InvalidArgumentException("Unknown field or relation '{$collection->getName()}.{$path}'.");
			}

			$name = $collection->getName() . '.' . $path;
			if ($this->operation !== ChangeOperation::Create) {
				throw new InvalidArgumentException("Nested array update of relation '{$name}' requires an explicit relation or child write.");
			}
			if ($mapping?->isVisible() === false || ! RelationMetadataResolver::hasPlanner($relation)) {
				throw new InvalidArgumentException("Relation '{$name}' is not writable in this array create.");
			}
			foreach ($schema?->getRelations() ?? [] as $declared) {
				if ($declared->getRelationName() !== $relation->getName()) {
					continue;
				}
				if ($declared !== $mapping) {
					throw new InvalidArgumentException("Use relation path '{$declared->getPath()}' for '{$name}'.");
				}

				break;
			}

			$childSchema = $mapping?->getRelatedSchema();
			$target = RelationTarget::requireFixed($relation)->getCollection();
			if ($value === null) {
				$relations[$path] = null;
			} elseif ($relation->getCardinality()->isSingle()) {
				$relations[$path] = $this->adaptArrayChild($value, $target, $childSchema, $name);
			} else {
				if (! is_array($value) || ! array_is_list($value)) {
					throw new InvalidArgumentException("Relation '{$name}' requires a list of child arrays.");
				}
				$relations[$path] = [];
				foreach ($value as $child) {
					$relations[$path][] = $this->adaptArrayChild($child, $target, $childSchema, $name);
				}
			}
		}

		return $relations === [] ? null : (object) $relations;
	}

	private function adaptArrayChild(
		mixed $value,
		CollectionInterface $collection,
		?RepresentationSchema $schema,
		string $relation,
	): stdClass {
		if (! is_array($value) || ($value !== [] && array_is_list($value))) {
			throw new InvalidArgumentException("Relation '{$relation}' requires child fields keyed by name.");
		}

		$nested = $this->adaptArrayRelations($value, $collection, $schema);

		return (object) array_replace($value, $nested === null ? [] : get_object_vars($nested));
	}

	/**
	 * @param list<string> $segments
	 * @return array{collection: ?CollectionInterface, values: array<string, mixed>}
	 */
	private function extractValuesForSourcePath(array $segments, PropertySnapshot $reader): array
	{
		if ($this->schema === null) {
			return ['collection' => null, 'values' => []];
		}

		foreach ($this->schema->getSources() as $source) {
			if ($source->getSelectionPath() === $segments) {
				$props = $reader->read($this->data, $this->schema->getGroupedPaths());

				return ['collection' => $source->getCollection(), 'values' => FieldValues::collect($this->schema->getAssignments($props, $segments))];
			}
		}

		return ['collection' => null, 'values' => []];
	}

	/**
	 * @param array<string, mixed> $values
	 * @return list<mixed>|null
	 */
	private function extractPrimaryKeyFromValues(CollectionInterface $def, array $values): ?array
	{
		if (! $def->hasPrimaryKey()) {
			return null;
		}
		$pk = [];
		foreach ($def->getPrimaryKey() as $col) {
			if (! isset($values[$col]) || $values[$col] instanceof ValueRef) {
				return null;
			}
			$pk[] = $values[$col];
		}

		return $pk;
	}
}
