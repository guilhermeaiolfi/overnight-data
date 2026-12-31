<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use Closure;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\MappingNode;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\SourceFieldExpression;
use ON\Data\Query\Relation\LoadBranch;
use ON\Data\Query\Relation\RelationLoadBranch;
use ON\Data\Query\Relation\RootLoadBranch;
use ON\Data\Record\KeyTuple;
use ON\Data\Record\Record;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\RepresentationNodeInterface;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\ValueNodeInterface;
use RuntimeException;
use WeakMap;

/**
 * Projects loaded records into PHP arrays and, for writable reads, builds
 * occurrence-specific {@see RecordRepresentation} trees alongside them.
 *
 * @phpstan-type Placement array{target: Record, identity: string, sources: array<string, Record>, expressions: array}
 */
final readonly class RepresentationBuilder
{
	public function __construct(private ConversionGateway $gateway)
	{
	}

	/**
	 * Bind each mapped DTO to its query-time {@see RecordRepresentation} by
	 * walking {@see MappingNode} segments before a parent constructor can reorder children.
	 *
	 * @param list<RecordRepresentation> $roots
	 * @param WeakMap<object, RecordRepresentation> $bindings
	 * @return Closure(MappingNode, object): void
	 */
	public static function bindMapped(array &$roots, WeakMap $bindings, bool $single = false): Closure
	{
		return static function (MappingNode $node, object $object) use (&$roots, $bindings, $single): void {
			$segments = [];
			while (($parent = $node->getParent()) !== null) {
				$segments[] = $node->getName();
				$node = $parent;
			}
			if ($single) {
				$representation = $roots[0] ?? null;
			} else {
				$index = array_pop($segments);
				$representation = $index !== null ? ($roots[$index] ?? null) : null;
			}
			if ($representation === null) {
				return;
			}

			while ($segments !== []) {
				$key = array_pop($segments);
				$relation = is_string($key) ? $representation->getRelation($key) : null;
				if ($relation === null) {
					return;
				}
				if (! $relation->isMany()) {
					$child = $relation->getChild(0);
				} else {
					$index = array_pop($segments);
					$child = is_int($index)
						? $relation->getChild($index)
						: (is_string($index) && ctype_digit($index) ? $relation->getChild((int) $index) : null);
				}
				if ($child === null) {
					return;
				}
				$representation = $child;
			}

			if (isset($bindings[$object]) && $bindings[$object] !== $representation) {
				throw new RuntimeException('A writable object cannot represent multiple fetched occurrences.');
			}
			$bindings[$object] = $representation;
		};
	}

	/** Project one loaded record into a public PHP array without allocating {@see RecordRepresentation}. */
	public function project(LoadBranch $branch, Record $record): array
	{
		return $this->projectNode($branch, $record);
	}

	/**
	 * Stream read-only public PHP arrays without allocating {@see RecordRepresentation}.
	 *
	 * @param list<array<string, mixed>>|null $rawRows
	 * @return iterable<int, array<string, mixed>>
	 */
	public function projectBranch(RootLoadBranch $root, ?array $rawRows = null): iterable
	{
		$columns = $root->getFetchMapping()->getColumns($root);
		foreach ($rawRows ?? $root->getRecords() as $item) {
			$rawFields = $extras = null;
			$record = $item;
			if (is_array($item)) {
				[$rawFields, $extras] = $columns->extract($item);
				$record = new Record($root->getCollection(), initialFields: $rawFields);
			}

			yield $this->projectNode($root, $record, rawFields: $rawFields, extras: $extras);
		}
	}

	/**
	 * Stream public PHP arrays while populating {@see RecordRepresentation} roots for a writable read.
	 *
	 * @param list<array<string, mixed>>|null $rawRows
	 * @param list<RecordRepresentation> $roots
	 * @return iterable<int, array<string, mixed>>
	 */
	public function buildBranch(RootLoadBranch $root, ?array $rawRows, array &$roots): iterable
	{
		$columns = $root->getFetchMapping()->getColumns($root);
		$sharedSources = [];
		foreach ($rawRows ?? $root->getRecords() as $item) {
			$rawFields = $extras = null;
			$record = $item;
			if (is_array($item)) {
				[$rawFields, $extras] = $columns->extract($item);
				$record = $root->ingest($root->getCollection(), $rawFields);
			}
			[$representation, $public] = $this->buildNode($root, $record, $sharedSources, rawFields: $rawFields, extras: $extras);
			$roots[] = $representation;

			yield $public;
		}
	}

	/**
	 * Build {@see RecordRepresentation} roots for flat writable rows that skipped relation assembly.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @param list<RecordRepresentation> $roots
	 * @return iterable<int, array<string, mixed>>
	 */
	public function buildFlat(RepresentationSchema $schema, array $rows, array &$roots): iterable
	{
		$representedKey = $schema->getRepresentedSourceKey();
		$publicFields = $schema->getFields(public: true);
		$ingested = [];

		foreach ($rows as $row) {
			$sources = [];
			$values = [];
			$present = [];
			foreach ($schema->getSources() as $source) {
				foreach ($source->getFields() as $field) {
					$path = $field->getPath();
					if (array_key_exists($path, $row)) {
						self::capture($sources, $field, $row[$path]);
						if ($field->isPublic()) {
							$present[$path] = true;
						}
					}
				}
			}
			foreach ($schema->getExpressions() as $expression) {
				$path = $expression->getPath();
				if (array_key_exists($path, $row)) {
					$values[$path] = $this->expression($expression->getExpression(), $row[$path]);
				}
			}

			$records = self::resolveSources($schema, $sources, $ingested);
			$materialized = new MaterializedFields($this->gateway);
			$bindings = array_diff_key($publicFields, $present) === [] ? $publicFields : array_intersect_key($publicFields, $present);
			foreach ($bindings as $path => $field) {
				$values[$path] = $materialized->get($field, $row[$path]);
			}

			$roots[] = new RecordRepresentation($schema, $records[$representedKey], $bindings, $records, $values);

			yield self::materializeValues($schema->getNodes(), $values);
		}
	}

	/**
	 * @param Placement|null $occurrence
	 * @param array<string, mixed>|null $rawFields
	 * @param array<string, mixed>|null $extras
	 * @return array<string, mixed>
	 */
	private function projectNode(
		LoadBranch $branch,
		Record $record,
		bool $projectScalars = true,
		?array $occurrence = null,
		?array $rawFields = null,
		?array $extras = null,
	): array {
		$schema = $branch->getRepresentationSchema();
		$readable = ($occurrence['sources'] ?? []) + [$schema->getRepresentedSourceKey() => $rawFields ?? $record];
		$values = $this->materializeScalars($branch, $record, $readable, $projectScalars, $occurrence['expressions'] ?? null, $extras);
		$public = self::materializeValues($schema->getNodes(), $values);

		foreach ($branch->getVisibleChildren($record) as $child) {
			$childBranch = $child['branch'];
			$childSelection = $childBranch->getSelection();
			$deferred = $childSelection->getRelationPath()->destination === null;
			$rows = [];
			foreach ($child['items'] as $item) {
				$target = is_array($item) ? $item['target'] : $item;
				$rows[] = $deferred
					? $childBranch->getDeferredProjection($target)
					: $this->projectNode($childBranch, $target, $childSelection->isSelected(), is_array($item) ? $item : null);
			}
			$public[$child['name']] = $child['many'] ? $rows : ($rows[0] ?? null);
		}

		return $public;
	}

	/**
	 * @param array<int, array<int, array<int|string, Record>>> $sharedSources
	 * @param Placement|null $occurrence
	 * @param array<string, mixed>|null $rawFields
	 * @param array<string, mixed>|null $extras
	 * @return array{RecordRepresentation, array<string, mixed>}
	 */
	private function buildNode(
		LoadBranch $branch,
		Record $record,
		array &$sharedSources,
		bool $projectScalars = true,
		?array $occurrence = null,
		?array $rawFields = null,
		?array $extras = null,
	): array {
		$schema = $branch->getRepresentationSchema();
		$representedKey = $schema->getRepresentedSourceKey();
		$links = $occurrence['sources'] ?? [];
		$sources = $this->resolveBranchSources($branch, $record, $links, $extras, $sharedSources);
		$readable = $rawFields === null ? $sources : [$representedKey => $rawFields] + $sources;
		$values = $this->materializeScalars($branch, $record, $readable, $projectScalars, $occurrence['expressions'] ?? null, $extras);
		$public = self::materializeValues($schema->getNodes(), $values);

		$relations = [];
		foreach ($branch->getVisibleChildren($record) as $child) {
			$childBranch = $child['branch'];
			$childSelection = $childBranch->getSelection();
			$deferred = $childSelection->getRelationPath()->destination === null;
			$rows = $members = $childReps = [];
			foreach ($child['items'] as $item) {
				$target = is_array($item) ? $item['target'] : $item;
				if ($deferred) {
					$rows[] = $childBranch->getDeferredProjection($target);
				} elseif ($child['promoted']) {
					$rows[] = $this->projectNode($childBranch, $target, $childSelection->isSelected(), is_array($item) ? $item : null);
				} else {
					[$childRep, $childPublic] = $this->buildNode($childBranch, $target, $sharedSources, $childSelection->isSelected(), is_array($item) ? $item : null);
					$childReps[] = $childRep;
					$members[] = $childRep->getRootRecord();
					$rows[] = $childPublic;
				}
			}
			$public[$child['name']] = $child['many'] ? $rows : ($rows[0] ?? null);
			if (! $deferred && ! $child['promoted']) {
				$relations[$child['name']] = new RelationBinding($child['many'], $members, $childBranch->getCoverage($record), children: $childReps);
			}
		}

		$fields = [];
		if ($projectScalars) {
			$publicFields = $schema->getFields(public: true);
			$fields = array_diff_key($publicFields, $values) === [] ? $publicFields : array_intersect_key($publicFields, $values);
		}

		return [
			new RecordRepresentation($schema, $sources[$representedKey] ?? $record, $fields, $sources, $values, $relations),
			$public,
		];
	}

	/**
	 * Materialize public fields, expressions, and computations once per occurrence.
	 *
	 * @param array<int|string, Record|array<string, mixed>> $readable
	 * @param array<string, mixed>|null $itemExpressions
	 * @param array<string, mixed>|null $extras
	 * @return array<string, mixed>
	 */
	private function materializeScalars(
		LoadBranch $branch,
		Record $record,
		array $readable,
		bool $projectScalars,
		?array $itemExpressions,
		?array $extras,
	): array {
		if (! $projectScalars) {
			return [];
		}
		$mapping = $branch->getFetchMapping();
		$plan = $mapping->getBranchPlan($branch);
		$materialized = new MaterializedFields($this->gateway);
		$values = [];

		foreach ($plan['fields'] as $node) {
			if (! $node->isPublic() || ! $mapping->readValue($branch, $record, $readable, $node, $value, $extras)) {
				continue;
			}
			$values[$node->getPath()] = $materialized->get($node, $value);
		}
		foreach ($plan['expressions'] as $node) {
			$path = $node->getPath();
			if ($itemExpressions !== null && array_key_exists($path, $itemExpressions)) {
				$value = $itemExpressions[$path];
			} elseif (! $mapping->readValue($branch, $record, $readable, $node, $value, $extras)) {
				continue;
			}
			$values[$path] = $this->expression($node->getExpression(), $value);
		}
		foreach ($plan['computed'] as $node) {
			$inputs = [];
			foreach ($node->getInputs() as $inputName => $inputField) {
				if (! $mapping->readInput($branch, $record, $readable, $inputField, $inputValue, $extras)) {
					throw LoadRuntimeException::missingRecordField($inputName);
				}
				$inputs[$inputName] = $materialized->get($inputField, $inputValue);
			}
			$values[$node->getPath()] = $node->evaluate($inputs);
		}

		return $values;
	}

	/**
	 * Resolve all source records for a writable occurrence upfront.
	 *
	 * @param array<int|string, Record> $links
	 * @param array<string, mixed>|null $extras
	 * @param array<int, array<int, array<int|string, Record>>> $sharedSources
	 * @return array<int|string, Record>
	 */
	private function resolveBranchSources(
		LoadBranch $branch,
		Record $record,
		array $links,
		?array $extras,
		array &$sharedSources,
	): array {
		$share = $branch instanceof RelationLoadBranch;
		$branchId = spl_object_id($branch);
		$recordId = spl_object_id($record);
		if ($share && isset($sharedSources[$branchId][$recordId])) {
			return $links === [] ? $sharedSources[$branchId][$recordId] : $links + $sharedSources[$branchId][$recordId];
		}

		$schema = $branch->getRepresentationSchema();
		$representedKey = $schema->getRepresentedSourceKey();
		$mapping = $branch->getFetchMapping();
		$plan = $mapping->getBranchPlan($branch);
		$rawValues = [];
		$readable = $links + [$representedKey => $record];

		foreach ($plan['fields'] as $node) {
			$sourceKey = $node->getSourcePathKey();
			if ($sourceKey === $representedKey || isset($links[$sourceKey])) {
				continue;
			}
			if ($mapping->readValue($branch, $record, $links, $node, $value, $extras)) {
				self::capture($rawValues, $node, $value);
			}
		}
		foreach ($plan['computed'] as $node) {
			foreach ($node->getInputs() as $inputField) {
				$sourcePath = $inputField->getSelectionPath();
				$sourceKey = $inputField->getSourcePathKey();
				if ($sourcePath === null || $sourcePath === [] || isset($links[$sourceKey])) {
					continue;
				}
				if ($mapping->readInput($branch, $record, $readable, $inputField, $inputValue, $extras)) {
					self::capture($rawValues, $inputField, $inputValue);
				}
			}
		}

		$ingested = [];
		$resolved = array_diff_key(self::resolveSources($schema, $readable + $rawValues, $ingested, $branch), $links);
		if ($share) {
			$sharedSources[$branchId][$recordId] = $resolved;
		}

		return $links === [] ? $resolved : $links + $resolved;
	}

	/**
	 * @param array<int|string, Record|array<string, mixed>> $sources
	 * @param array<int|string, Record> $ingested
	 * @return array<int|string, Record>
	 */
	private static function resolveSources(RepresentationSchema $schema, array $sources, array &$ingested, ?LoadBranch $branch = null): array
	{
		$records = [];
		foreach ($schema->getSources() as $source) {
			$key = $source->getPathKey();
			$fields = $sources[$key] ?? [];
			if ($fields instanceof Record) {
				$records[$key] = $fields;

				continue;
			}
			$collection = $source->getCollection();
			if ($collection->hasPrimaryKey() && KeyTuple::extract($collection->getPrimaryKey(), $fields) !== null) {
				if ($source->isFlat()) {
					// A flat source can have the same key as an unmatched row in this loader.
					$records[$key] = new Record($collection, initialFields: $fields);
				} elseif ($branch !== null) {
					$records[$key] = $branch->ingest($collection, $fields);
				} else {
					$record = new Record($collection, initialFields: $fields);
					$id = $record->getIdentity();
					$records[$key] = $ingested[$id] = isset($ingested[$id]) ? $ingested[$id]->withValues($fields) : $record;
				}

				continue;
			}
			$required = ! $source->isFlat();
			foreach ($source->getFields() as $field) {
				if (! $field->shouldSkipWhenMissing() || isset($fields[$field->getFieldName()])) {
					$required = true;

					break;
				}
			}
			if ($required) {
				throw new RuntimeException("Writable result for '{$collection->getName()}' is missing primary key identity.");
			}
		}

		return $records;
	}

	/**
	 * @param array<string, RepresentationNodeInterface> $nodes
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	private static function materializeValues(array $nodes, array $values): array
	{
		$result = [];
		foreach ($nodes as $name => $node) {
			if (! $node instanceof ValueNodeInterface || ! $node->isPublic()) {
				continue;
			}
			if ($node instanceof ObjectNode) {
				$result[$name] = self::materializeValues($node->children, $values);

				continue;
			}
			$path = $node->getPath();
			if (array_key_exists($path, $values)) {
				$result[$name] = $values[$path];
			}
		}

		return $result;
	}

	private function expression(object $expression, mixed $value): mixed
	{
		if ($expression instanceof AliasedExpression) {
			$expression = $expression->getExpression();
		}
		$field = $expression instanceof FieldRef || $expression instanceof SourceFieldExpression ? $expression->getField() : null;

		return $field === null ? $value : $this->gateway->to(
			StorageRepresentation::class,
			$value,
			PhpRepresentation::class,
			LeafNodeResolution::fromField($field),
		);
	}

	/** @param array<int|string, array<string, mixed>> $sources */
	private static function capture(array &$sources, FieldNode $field, mixed $value): void
	{
		$key = $field->getSourcePathKey();
		$name = $field->getFieldName();
		if (isset($sources[$key]) && array_key_exists($name, $sources[$key]) && $sources[$key][$name] !== $value) {
			throw new RuntimeException("Projection aliases disagree on field '{$name}' of '{$field->getCollectionName()}'.");
		}
		$sources[$key][$name] = $value;
	}
}
