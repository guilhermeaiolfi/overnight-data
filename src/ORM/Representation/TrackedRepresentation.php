<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation;

use BackedEnum;
use DateTimeInterface;
use LogicException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\ResolvedMember;
use ON\Data\Query\Result\RecordRepresentation;
use ON\Data\Record\Record;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Support\Exception\ImmutableValueException;
use ON\Data\Support\ImmutableValue;
use RuntimeException;
use function spl_object_id;

/**
 * Per-DTO tracked representation state:
 * - Required RepresentationSchema shared by the projection (memoizes getSources());
 * - Immutable confirmed {@see RecordRepresentation} alongside mutable edit baselines;
 * - Lightweight map of canonical Record by source ($recordsBySourceKey, relative to the iterated item);
 * - Per-path baselines, per-relation coverage, and ignored flag.
 */
final class TrackedRepresentation
{
	public RecordRepresentation $representation;
	/** @var array<string, mixed> */
	public array $fieldBaseline = [];
	/** @var array<string, array{value: mixed, decomposed?: array<string, mixed>}> */
	public array $computedBaseline = [];
	/** @var array<string, mixed> */
	public array $unselectedBaseline = [];
	/** @var array<string, array{coverage: RelationCoverage, members: list<Record>, singular: bool, filtered: bool, orderSpec: ?string, relationName?: string, storesRecords?: bool, memberClass?: class-string, occurrences?: array<int, array{Record, Record}>}> */
	public array $relationBaselines = [];
	public bool $ignored = false;
	public readonly ?Record $occurrence;

	/**
	 * @param array<string|int, Record> $recordsBySourceKey
	 * @param array<array-key, mixed> $properties
	 * @param array<string, FieldNode> $fieldBindings
	 * @param array<string, mixed> $computed
	 */
	public function __construct(
		public RepresentationSchema $schema,
		public readonly array $recordsBySourceKey,
		array $properties,
		array $fieldBindings = [],
		array $computed = [],
	) {
		if (! isset($recordsBySourceKey[$schema->getRepresentedSourceKey()])) {
			throw new RuntimeException("Writable result for '{$schema->getCollectionName()}' has no root source identity.");
		}
		$this->occurrence = $schema->getRepresentedPath() === [] ? null : ($recordsBySourceKey[''] ?? null);
		$this->representation = new RecordRepresentation(
			$schema,
			$this->getRootRecord(),
			$fieldBindings,
			$recordsBySourceKey,
			$computed,
		);

		foreach ($schema->getFields(public: true) as $path => $field) {
			if (isset($recordsBySourceKey[$field->getSourcePathKey()]) && array_key_exists($path, $properties)) {
				$this->fieldBaseline[$path] = self::isolateField($properties[$path], $path);
			}
		}
		foreach ($schema->getComputedNodes() as $computed) {
			$path = $computed->getPath();
			if (! array_key_exists($path, $properties)) {
				continue;
			}
			$entry = ['value' => self::isolateComputed($properties[$path], $path)];
			if ($computed->isWritable()) {
				$allConfirmed = true;
				foreach ($computed->getOutputs() as $outputField) {
					$rec = $recordsBySourceKey[$outputField->getSourcePathKey()] ?? null;
					if ($rec !== null && ! $rec->has($outputField->getFieldName())) {
						$allConfirmed = false;

						break;
					}
				}
				if (! $allConfirmed) {
					// Capture each unconfirmed logical assignment before application code can edit it.
					$entry['decomposed'] = array_map(
						static fn (mixed $value) => self::isolateComputed($value, $path),
						$computed->decompose($entry['value']),
					);
				}
			}
			$this->computedBaseline[$path] = $entry;
		}
		// Only keep defaults that can become writes. Other properties could retain entire object graphs.
		foreach ($properties as $path => $value) {
			if (is_string($path) && self::unselectedWritableField($schema, $path, $value) !== null) {
				$this->unselectedBaseline[$path] = self::isolateField($value, $path);
			}
		}
	}

	/** @internal */
	public static function isolateField(mixed $value, string $path): mixed
	{
		try {
			return ImmutableValue::isolate($value);
		} catch (ImmutableValueException $error) {
			throw new ImmutableValueException("Cannot isolate field '{$path}': {$error->getMessage()}", 0, $error);
		}
	}

	/** @internal */
	public static function isolateComputed(mixed $value, string $path): mixed
	{
		try {
			return ImmutableValue::isolate($value);
		} catch (ImmutableValueException $error) {
			throw new ImmutableValueException("Cannot isolate computed '{$path}': {$error->getMessage()}", 0, $error);
		}
	}

	/** @internal Resolve a candidate in the same scope at attachment and sync. */
	public static function unselectedWritableField(RepresentationSchema $schema, string $path, mixed $value): ?FieldInterface
	{
		if ($schema->hasPath($path) || str_contains($path, '.')) {
			return null;
		}

		$resolved = ($schema->getOrigin() ?? $schema->getCollection())->resolveMember($path);
		if (! $resolved instanceof ResolvedMember || ! $resolved->writable || ! $resolved->member instanceof FieldInterface) {
			return null;
		}

		$field = $resolved->member;
		if ($schema->getCollection()->hasRelation($path)
			&& ((is_object($value) && ! $value instanceof DateTimeInterface && ! $value instanceof BackedEnum)
				|| (is_array($value) && $field->getType() !== 'json'))) {
			return null;
		}

		return $field->isHidden() ? null : $field;
	}

	public function getRootRecord(): Record
	{
		return $this->recordsBySourceKey[$this->schema->getRepresentedSourceKey()]
			?? throw new LogicException("TrackedRepresentation for '{$this->schema->getCollectionName()}' has no root record.");
	}

	public function getRecordForField(FieldNode $field): ?Record
	{
		return $this->getRecordForSourceKey($field->getSourcePathKey());
	}

	public function getRecordForSourceKey(string|int $sourceKey): ?Record
	{
		return $this->recordsBySourceKey[$sourceKey] ?? null;
	}

	/** @internal Extend this DTO's schema on commit without mutating the shared schema used by other DTOs. */
	public function extendSchema(FieldNode ...$fields): void
	{
		if ($fields === []) {
			return;
		}
		$this->schema = $this->schema->withAdditionalFields(...$fields);
		$this->representation = $this->representation->withBindings(schema: $this->schema);
		foreach ($fields as $field) {
			unset($this->unselectedBaseline[$field->getPath()]);
		}
	}

	/** @param array<int, array<string, mixed>> $fields */
	public function hasPublishedSource(array $fields): bool
	{
		foreach ($this->recordsBySourceKey as $record) {
			if (isset($fields[spl_object_id($record)])) {
				return true;
			}
		}

		return false;
	}
}
