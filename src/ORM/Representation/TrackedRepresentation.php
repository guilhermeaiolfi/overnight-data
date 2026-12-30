<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation;

use BackedEnum;
use DateTimeInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\ResolvedMember;
use ON\Data\Query\Result\RecordRepresentation;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RepresentationSchema;
use RuntimeException;

/**
 * Per-DTO tracked representation state:
 * - Required RepresentationSchema shared by the projection (memoizes getSources());
 * - Immutable confirmed {@see RecordRepresentation} alongside mutable edit baselines;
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
	/** @var array<string, array{coverage: RelationCoverage, members: list<Record>, singular: bool, filtered: bool, orderSpec: ?string, relationName?: string, storesRecords?: bool, memberClass?: class-string, occurrences?: array<array-key, array{Record, Record}>}> */
	public array $relationBaselines = [];
	public bool $ignored = false;

	/**
	 * @param array<string|int, Record> $recordsBySourceKey
	 * @param array<array-key, mixed> $properties
	 * @param array<string, FieldNode> $fieldBindings
	 * @param array<string, mixed> $computed
	 */
	public function __construct(
		public RepresentationSchema $schema,
		array $recordsBySourceKey,
		array $properties,
		array $fieldBindings = [],
		array $computed = [],
	) {
		if (! isset($recordsBySourceKey[$schema->getRepresentedSourceKey()])) {
			throw new RuntimeException("Writable result for '{$schema->getCollectionName()}' has no root source identity.");
		}
		$this->representation = new RecordRepresentation(
			$schema,
			$recordsBySourceKey[$schema->getRepresentedSourceKey()],
			$fieldBindings,
			$recordsBySourceKey,
			$computed,
		);

		foreach ($schema->getFields(public: true) as $path => $field) {
			if (isset($recordsBySourceKey[$field->getSourcePathKey()]) && array_key_exists($path, $properties)) {
				$this->fieldBaseline[$path] = $properties[$path];
			}
		}
		foreach ($schema->getComputedNodes() as $computed) {
			$path = $computed->getPath();
			if (! array_key_exists($path, $properties)) {
				continue;
			}
			$entry = ['value' => $properties[$path]];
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
					$entry['decomposed'] = $computed->decompose($entry['value']);
				}
			}
			$this->computedBaseline[$path] = $entry;
		}
		// Only keep defaults that can become writes. Other properties could retain entire object graphs.
		foreach ($properties as $path => $value) {
			if (is_string($path) && self::unselectedWritableField($schema, $path, $value) !== null) {
				$this->unselectedBaseline[$path] = $value;
			}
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

	/** @param array<array-key, array<string, true>> $publishedFields */
	public function refresh(RecordStore $store, array $publishedFields): void
	{
		// A sibling read can advance the store without changing what this DTO observed.
		$confirmed = static function (Record $observed) use ($store, $publishedFields): Record {
			$current = $store->getCurrent($observed);

			return $current->isDeleted() || isset($publishedFields[$observed->getIdentityHash()]) ? $current : $observed;
		};
		$sources = array_map($confirmed, $this->representation->getSources());
		if ($sources !== $this->representation->getSources()) {
			$this->representation = new RecordRepresentation(
				$this->schema,
				$sources[$this->schema->getRepresentedSourceKey()],
				$this->representation->getFields(),
				$sources,
				$this->representation->getValues(),
				$this->representation->getRelations(),
			);
		}
		foreach ($this->relationBaselines as $path => $entry) {
			$this->relationBaselines[$path]['members'] = array_map($confirmed, $entry['members']);
			foreach ($entry['occurrences'] ?? [] as $id => $pair) {
				$this->relationBaselines[$path]['occurrences'][$id] = array_map($confirmed, $pair);
			}
		}
	}

	public function getRootRecord(): Record
	{
		return $this->representation->getRootRecord();
	}

	public function getOccurrence(): ?Record
	{
		return $this->schema->getRepresentedPath() === [] ? null : $this->representation->getSource('');
	}

	public function getRecordForField(FieldNode $field): ?Record
	{
		return $this->getRecordForSourceKey($field->getSourcePathKey());
	}

	public function getRecordForSourceKey(string|int $sourceKey): ?Record
	{
		return $this->representation->getSource($sourceKey);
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

	/** @param array<array-key, array<string, mixed>> $fields */
	public function hasPublishedSource(array $fields): bool
	{
		foreach ($this->representation->getSources() as $record) {
			if (isset($fields[$record->getIdentityHash()])) {
				return true;
			}
		}

		return false;
	}
}
