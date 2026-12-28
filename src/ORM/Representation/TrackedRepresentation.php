<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation;

use LogicException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\ResolvedMember;
use ON\Data\Record\Record;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\ValueNodeInterface;
use ON\Data\Support\Exception\ValueSnapshotException;
use ON\Data\Support\ValueSnapshot;
use RuntimeException;
use function spl_object_id;

/**
 * Estado por representação (DTO) rastreada:
 * - RepresentationSchema obrigatório e compartilhado pela projeção (memoriza getSources());
 * - Mapa leve de Record canônico por origem ($recordsBySourceKey, relativo ao item iterado);
 * - Baselines próprios por caminho, cobertura relacional própria e flag ignored.
 * Zero fieldBindings duplicados por DTO, zero $record raiz redundante.
 */
final class TrackedRepresentation
{
	/** @var array<string, mixed> */
	public array $fieldBaseline = [];
	/** @var array<string, array{snapshot: mixed, decomposed?: array<string, mixed>}> */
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
	 */
	public function __construct(
		public RepresentationSchema $schema,
		public readonly array $recordsBySourceKey,
		array $properties,
	) {
		if (! isset($recordsBySourceKey[$schema->getRepresentedSourceKey()])) {
			throw new RuntimeException("Writable result for '{$schema->getCollectionName()}' has no root source identity.");
		}
		$this->occurrence = $schema->getRepresentedPath() === [] ? null : ($recordsBySourceKey[''] ?? null);

		foreach ($schema->fieldBindings() as $path => [$source]) {
			if (isset($recordsBySourceKey[$source]) && array_key_exists($path, $properties)) {
				$this->fieldBaseline[$path] = $properties[$path];
			}
		}
		foreach ($schema->getComputedNodes() as $computed) {
			$path = $computed->getPath();
			if (! array_key_exists($path, $properties)) {
				continue;
			}
			$entry = ['snapshot' => self::snapshotComputed($properties[$path], $path)];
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
					// An adopted value may contain mutable descendants even inside a readonly object.
					// Capture each unconfirmed logical assignment before application code can edit it.
					$entry['decomposed'] = array_map(
						static fn (mixed $value) => self::snapshotComputed($value, $path),
						$computed->decompose($properties[$path]),
					);
				}
			}
			$this->computedBaseline[$path] = $entry;
		}
		// Only keep defaults that can become writes. Other properties could retain entire object graphs.
		foreach ($properties as $path => $value) {
			if (is_string($path) && self::unselectedWritableField($schema, $path) !== null) {
				$this->unselectedBaseline[$path] = $value;
			}
		}
	}

	/** @internal */
	public static function snapshotComputed(mixed $value, string $path): mixed
	{
		try {
			return ValueSnapshot::capture($value);
		} catch (ValueSnapshotException $error) {
			throw new ValueSnapshotException("Cannot snapshot computed '{$path}': {$error->getMessage()}", 0, $error);
		}
	}

	/** @internal Resolve a candidate in the same scope at attachment and sync. */
	public static function unselectedWritableField(RepresentationSchema $schema, string $path): ?FieldInterface
	{
		if ($schema->hasPath($path) || str_contains($path, '.')) {
			return null;
		}

		$resolved = ($schema->getOrigin() ?? $schema->getCollection())->resolveMember($path);
		if (! $resolved instanceof ResolvedMember || ! $resolved->writable || ! $resolved->member instanceof FieldInterface) {
			return null;
		}

		return $resolved->member->isHidden() ? null : $resolved->member;
	}

	public function rootRecord(): Record
	{
		return $this->recordsBySourceKey[$this->schema->getRepresentedSourceKey()]
			?? throw new LogicException("TrackedRepresentation for '{$this->schema->getCollectionName()}' has no root record.");
	}

	public function recordForField(FieldNode $field): ?Record
	{
		return $this->recordForSourceKey($field->getSourcePathKey());
	}

	public function recordForSourceKey(string|int $sourceKey): ?Record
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
		foreach ($fields as $field) {
			unset($this->unselectedBaseline[$field->getPath()]);
		}
	}

	/**
	 * @internal Extend this DTO's schema with flat or grouped value nodes without mutating the shared schema.
	 * @param list<array{0: ValueNodeInterface, 1: non-empty-list<string>|null}> $nodes
	 */
	public function extendSchemaNodes(array $nodes): void
	{
		if ($nodes === []) {
			return;
		}
		$this->schema = $this->schema->withAdditionalNodes($nodes);
		foreach ($nodes as [$node]) {
			unset($this->unselectedBaseline[$node->getPath()]);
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
