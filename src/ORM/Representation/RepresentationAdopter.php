<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation;

use function array_key_exists;
use Closure;
use function count;
use function implode;
use function in_array;
use InvalidArgumentException;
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
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\RepresentationSource;
use RuntimeException;
use function spl_object_id;
use function sprintf;

/**
 * Resolves identities, source records, and deferred children for external DTO adoption
 * without confirming unverified DTO attributes in RecordStore.
 *
 * @internal
 */
final readonly class RepresentationAdopter
{
	/** @param Closure(CollectionInterface): CollectionInterface $bindCollection */
	public function __construct(
		private RecordStore $recordStore,
		private RepresentationTracker $tracker,
		private ConversionGateway $gateway,
		private Closure $bindCollection,
	) {
	}

	/**
	 * @param array<array-key, mixed> $properties
	 * @return array<int|string, Record>
	 */
	public function resolveSources(
		RepresentationSchema $schema,
		array $properties,
		?Key $explicitRootKey,
		?RecordRepresentation $existing,
	): array {
		if ($existing !== null) {
			$root = $schema->getSource($schema->getRepresentedPath());
			if ($root !== null) {
				$collection = ($this->bindCollection)($root->getCollection());
				$identity = $this->resolveRootKey($root, $properties, $explicitRootKey);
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
			$record = $this->bindSource($source, $properties, $explicitRootKey);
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

	/**
	 * @param array<int|string, Record> $sources
	 * @return array<string, FieldNode>
	 */
	public function getFieldBindings(RepresentationSchema $schema, array $sources): array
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

	/**
	 * Defer new adopted children with no populated PK; reject partially populated composite PKs immediately.
	 *
	 * @param array<int, RecordRepresentation> $staged
	 */
	public function shouldDeferChild(
		object $child,
		RepresentationSchema $childSchema,
		PropertySnapshot $reader,
		array $staged,
	): bool {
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

	/** @param array<array-key, mixed> $properties */
	private function bindSource(RepresentationSource $source, array $properties, ?Key $explicitRootKey): ?Record
	{
		$key = $source->isRepresented()
			? $this->resolveRootKey($source, $properties, $explicitRootKey)
			: $this->resolveKey($source, $properties);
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
	private function resolveRootKey(RepresentationSource $source, array $visible, ?Key $explicitRootKey): array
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

		return $this->resolveKey($source, $visible) ?? throw new RuntimeException(sprintf(
			"Writable result for '%s' is missing primary key identity (%s).",
			$collectionName,
			implode(', ', $source->getCollection()->getPrimaryKey()),
		));
	}

	/**
	 * @param array<array-key, mixed> $visible
	 * @return array<string, mixed>|null
	 */
	private function resolveKey(RepresentationSource $source, array $visible): ?array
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
				LeafNodeResolution::fromField($collection->getFields()->get($name)),
			);
		}

		return $key;
	}
}
