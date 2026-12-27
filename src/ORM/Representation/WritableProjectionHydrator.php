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
use ON\Data\Mapper\PropertySnapshot;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Write\EntityRef;
use ON\Data\ORM\Write\WriteIntent;
use function ON\Data\Record\fieldValuesEqual;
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
	public function __construct(private Session $session, private ConversionGateway $gateway)
	{
	}

	/**
	 * @param list<object> $objects
	 * @param WeakMap<object, array{Record, object}> $bindings
	 */
	public function attach(RepresentationSchema $schema, array $objects, WeakMap $bindings): void
	{
		$reader = new PropertySnapshot($this->gateway);
		foreach ($objects as $object) {
			$this->attachObject($object, $schema, $reader, $bindings);
		}
	}

	/** Adopt by identity without confirming the object's values in the store. */
	public function adopt(object $dto, RepresentationSchema $schema, ?Key $rootKey = null): void
	{
		$this->session->records()->atomic(fn () => $this->attachObject(
			$dto,
			$schema,
			new PropertySnapshot($this->gateway),
			explicitRootKey: $rootKey,
		));
	}

	/** @param WeakMap<object, array{Record, object}>|null $bindings */
	private function attachObject(
		object $dto,
		RepresentationSchema $schema,
		PropertySnapshot $reader,
		?WeakMap $bindings = null,
		?Key $explicitRootKey = null,
	): TrackedRepresentation {
		$tracker = $this->session->representations;
		$existing = $tracker->trackedOf($dto);
		$properties = $reader->read($dto, $schema->getGroupedFieldPaths());
		$entry = [];
		if ($bindings !== null) {
			$entry = $this->consumeBinding($dto, $schema, $bindings, $existing);
			$sources = $entry['sources'];
		} else {
			$sources = $this->adoptedSources($schema, $properties, $explicitRootKey, $existing);
		}
		if ($existing !== null) {
			return $existing;
		}

		// Register before descending so a shared or cyclic object has one baseline.
		$tracked = $tracker->attach($dto, $schema, $sources, $properties, $entry['fields'] ?? null, $entry['values'] ?? []);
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

			$selection = $entry['relations'][$path] ?? [];
			if ($bindings !== null) {
				$this->validateMembers($path, $items, $selection, $bindings);
			}

			$childSchema = $relation->getRelatedSchema();
			$members = [];
			$memberClass = null;
			foreach ($items as $item) {
				if (! is_object($item) || ($bindings === null && $this->shouldDeferUnidentifiedChild($item, $childSchema, $reader))) {
					continue;
				}
				$memberClass ??= $item::class;
				$members[] = $this->attachObject($item, $childSchema, $reader, $bindings)->rootRecord();
			}

			$coverage = $selection['coverage'] ?? RelationCoverage::Unknown;
			if ($bindings === null && $members !== []) {
				$coverage = $many ? RelationCoverage::Partial : RelationCoverage::Full;
			}
			$tracker->trackRelation(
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

	/** @param WeakMap<object, array{Record, object}> $bindings */
	private function consumeBinding(object $dto, RepresentationSchema $schema, WeakMap $bindings, ?TrackedRepresentation $existing): array
	{
		[$start, $context] = $bindings[$dto] ?? throw new RuntimeException('Writable result requires a mapped object binding.');
		unset($bindings[$dto]);
		$entry = $start->context($context)
			?? throw new RuntimeException("Writable result for '{$schema->getCollectionName()}' has no bound execution context.");

		$sources = [];
		foreach ($schema->getSources() as $source) {
			$key = $source->getPathKey();
			$record = $entry['sources'][$key] ?? null;
			if ($record !== null && (! $record instanceof Record
				|| $record->collection !== $source->getCollection() || ! $record->hasKey()
				|| ! $this->session->records()->contains($record))) {
				throw new RuntimeException("Writable source '{$key}' must identify a managed record of the selected collection.");
			}
			if ($existing !== null && $existing->recordForSourceKey($key) !== $record) {
				throw new RuntimeException("A tracked object cannot represent different fetched sources for '{$schema->getCollectionName()}'.");
			}
			if ($record !== null) {
				$sources[$key] = $record;
			}
		}
		$entry['sources'] = $sources;

		return $entry;
	}

	/**
	 * Constructors may reorder objects. Match each occurrence by record and context before consuming it.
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

	/** @return array<int|string, Record> */
	private function adoptedSources(RepresentationSchema $schema, array $properties, ?Key $explicitRootKey, ?TrackedRepresentation $existing): array
	{
		if ($existing !== null) {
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

			return $existing->recordsBySourceKey;
		}

		$records = $valuesByRecord = [];
		foreach ($schema->getSources() as $source) {
			$record = $this->bindAdopted($source, $properties, $explicitRootKey);
			if ($record === null) {
				continue;
			}
			$records[$source->getPathKey()] = $record;
			foreach ($source->getFields() as $field) {
				$path = $field->getPath();
				if (array_key_exists($path, $properties)) {
					$this->checkAlias($valuesByRecord, $record, $field, $properties[$path]);
				}
			}
		}

		return $records;
	}

	/** Different projection paths can identify the same record and field. */
	private function checkAlias(array &$seen, Record $record, FieldNode $field, mixed $value): void
	{
		$id = spl_object_id($record);
		$name = $field->getFieldName();
		$previous = $seen[$id][$name] ?? null;
		if ($previous !== null && ! fieldValuesEqual($previous['value'], $value)) {
			throw new RuntimeException(sprintf(
				"Projection aliases '%s' and '%s' disagree on field '%s' of '%s'.",
				$previous['path'],
				$field->getPath(),
				$name,
				$record->collection->getName(),
			));
		}
		$seen[$id][$name] = ['path' => $field->getPath(), 'value' => $value];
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
	private function shouldDeferUnidentifiedChild(object $child, RepresentationSchema $childSchema, PropertySnapshot $reader): bool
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

		$visible = $reader->read($child, $childSchema->getGroupedFieldPaths());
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
