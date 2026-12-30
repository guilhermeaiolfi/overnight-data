<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use ON\Data\Mapper\ConversionGateway;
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
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\RepresentationNodeInterface;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\ValueNodeInterface;
use RuntimeException;
use Throwable;

/**
 * Builds occurrence-specific {@see RecordRepresentation} instances for loaded records
 * and materializes public arrays exclusively through {@see RecordRepresentation::has()}
 * and {@see RecordRepresentation::get()}.
 *
 * @phpstan-type Placement array{target: Record, identity: string, sources: array<string, Record>, expressions: array}
 * @phpstan-type ChildValue Record|Placement|list<Record|Placement>|null
 * @phpstan-type HiddenPromotion array{branch: RelationLoadBranch, collection: bool, items: array<int|string, Record|array>}
 * @phpstan-type HiddenPromotions array<string, HiddenPromotion>
 */
final class RepresentationBuilder
{
	/** @var array<int, array<int, array{array<int|string, Record>, array<string, true>}>> Branch and target to resolved shared sources and omitted field paths. */
	private array $sharedSources = [];

	public function __construct(private readonly ConversionGateway $gateway)
	{
	}

	/**
	 * Build representations for flat managed rows that skipped relation assembly
	 * and stream materialized public arrays.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @param list<RecordRepresentation> $roots Populated before each row is yielded.
	 * @return iterable<int, array<string, mixed>>
	 */
	public function bindFlat(RootLoadBranch $root, RepresentationSchema $schema, array $rows, array &$roots): iterable
	{
		$representedKey = $schema->getRepresentedSourceKey();

		try {
			foreach ($rows as $row) {
				[$sources, $computed, $bindings] = $this->extractFlat($schema, $row);
				$records = self::resolveSources($root, $schema, $sources);
				$record = $records[$representedKey];
				$values = new MaterializedFields($this->gateway);
				foreach ($bindings as $path => $field) {
					$computed[$path] = $values->get($field, $row[$path]);
				}
				$representation = new RecordRepresentation($schema, $record, $bindings, $records, $computed);
				$roots[] = $representation;

				yield $this->materialize($representation);
			}
		} catch (Throwable $failure) {
			$root->releaseSelections();

			throw $failure;
		}
	}

	/**
	 * Build representations for loaded records and stream materialized public rows.
	 *
	 * - Managed reads pass `$roots` and keep representations alive until the caller attaches them.
	 * - Detached reads omit `$roots` so temporary representations are freed as rows stream.
	 *
	 * Flat joins retain every raw row. With relation attachments the loaders
	 * have already folded the rows into ordered root records.
	 *
	 * @param list<array<string, mixed>>|null $rawRows
	 * @param list<RecordRepresentation>|null $roots Populated before each row is yielded when requested.
	 * @return iterable<int, array<string, mixed>>
	 */
	public function processRoot(
		RootLoadBranch $root,
		?array $rawRows,
		?array &$roots = null,
	): iterable {
		$release = $roots === null;
		$columns = $root->getFetchMapping()->getColumns($root);

		try {
			foreach ($rawRows ?? $root->getRecords() as $item) {
				$fields = null;
				$record = $item;
				if (is_array($item)) {
					[$fields, $extras] = $columns->extract($item);
					$record = $root->ingest($root->getCollection(), $fields);
					$root->setExtras($record, $extras);
				}

				$representation = $this->buildRepresentation($root, $record, projectScalars: true, rowFields: $fields);
				if ($roots !== null) {
					$roots[] = $representation;
				}

				yield $this->materialize($representation);
			}
		} catch (Throwable $failure) {
			$release = true;

			throw $failure;
		} finally {
			$this->sharedSources = [];
			if ($release) {
				$root->releaseSelections();
			}
		}
	}

	/** @internal A dynamic target can occur under multiple owners. */
	public function project(RootLoadBranch $root, Record $record): array
	{
		return $this->materialize($this->buildRepresentation($root, $record, projectScalars: true));
	}

	/**
	 * Materialize a public array exclusively from a {@see RecordRepresentation}.
	 *
	 * @return array<string, mixed>
	 */
	private function materialize(RecordRepresentation $representation): array
	{
		$public = self::materializeValues($representation->getSchema()->getNodes(), $representation);

		foreach ($representation->getRelations() as $name => $binding) {
			if ($binding->isDeferred()) {
				$public[$name] = $representation->get($name);

				continue;
			}
			if (! $binding->isMany()) {
				$child = $binding->getChild(0);
				$public[$name] = $child === null ? null : $this->materialize($child);

				continue;
			}
			$items = [];
			foreach ($binding->getChildren() as $child) {
				$items[] = $this->materialize($child);
			}
			$public[$name] = $items;
		}

		return $public;
	}

	/**
	 * @param array<string, RepresentationNodeInterface> $nodes
	 * @return array<string, mixed>
	 */
	private static function materializeValues(array $nodes, RecordRepresentation $representation): array
	{
		$result = [];
		foreach ($nodes as $name => $node) {
			if (! $node instanceof ValueNodeInterface || ! $node->isPublic()) {
				continue;
			}
			if ($node instanceof ObjectNode) {
				$result[$name] = self::materializeValues($node->children, $representation);

				continue;
			}
			$path = $node->getPath();
			if ($representation->has($path)) {
				$result[$name] = $representation->get($path);
			}
		}

		return $result;
	}

	private function buildRepresentation(
		LoadBranch $branch,
		Record $record,
		bool $projectScalars,
		?array $occurrence = null,
		?array $rowFields = null,
	): RecordRepresentation {
		$schema = $branch->getRepresentationSchema();
		[$fieldBindings, $sources, $computed] = $this->bindScalars($branch, $record, $projectScalars, $occurrence, $rowFields);
		$rootKey = $schema->getRepresentedSourceKey();
		if ($rowFields !== null) {
			// A repeated root shares its record, but each flat result owns its selection.
			foreach ($fieldBindings as $path => $field) {
				if ($field->getSourcePathKey() === $rootKey && ! array_key_exists($field->getFieldName(), $rowFields)) {
					unset($fieldBindings[$path], $computed[$path]);
				}
			}
		}
		/** @var array<string, RelationBinding> $relations */
		$relations = [];

		foreach ($branch->getChildren() as $level) {
			$child = $level->getResult();
			$name = $child->getSelection()->getName();
			if ($child->getSelection()->isVisible()) {
				$value = $child->getMembers($record);
				if ($child->getSelection()->getRelationPath()->destination === null) {
					$computed[$name] = $this->extractDeferredProjection($child, $value);
					$relations[$name] = new RelationBinding(
						many: $child->returnsMany(),
						coverage: $level->getCoverage($record),
						deferred: true,
					);

					continue;
				}
				$relations[$name] = $this->bindVisibleRelation($child, $value, $child->returnsMany(), $record);

				continue;
			}

			$this->mergeBoundPromotions(
				$computed,
				$relations,
				$this->collectHiddenOutput($child, $child->getMembers($record)),
			);
		}

		$rootRecord = $sources[$rootKey] ?? $record;

		return new RecordRepresentation($schema, $rootRecord, $fieldBindings, $sources, $computed, $relations);
	}

	/** @param ChildValue $value */
	private function bindVisibleRelation(
		RelationLoadBranch $branch,
		Record|array|null $value,
		bool $many,
		?Record $owner = null,
	): RelationBinding {
		$members = [];
		$children = [];

		$items = is_array($value) && array_is_list($value) ? $value : ($value === null ? [] : [$value]);
		foreach ($items as $item) {
			$child = $this->bindVisibleItem($branch, $item);
			$members[] = $child->getRootRecord();
			$children[] = $child;
		}

		return new RelationBinding(
			many: $many,
			members: $members,
			coverage: $owner === null ? RelationCoverage::Unknown : $branch->getCoverage($owner),
			schema: $branch->getRepresentationSchema(),
			children: $children,
			slices: $owner !== null && $branch->isManaged() ? $branch->getFirst()->getSlices($owner) : [],
		);
	}

	/** @param Record|Placement $item */
	private function bindVisibleItem(RelationLoadBranch $branch, Record|array $item): RecordRepresentation
	{
		$record = is_array($item) ? $item['target'] : $item;

		return $this->buildRepresentation(
			$branch,
			$record,
			projectScalars: $branch->getSelection()->isSelected(),
			occurrence: is_array($item) ? $item : null,
		);
	}

	/**
	 * @param ChildValue $value
	 */
	private function extractDeferredProjection(RelationLoadBranch $branch, Record|array|null $value): mixed
	{
		if (is_array($value) && array_is_list($value)) {
			$out = [];
			foreach ($value as $item) {
				$rec = is_array($item) ? $item['target'] : $item;
				$out[] = $branch->getDeferredProjection($rec);
			}

			return $out;
		}
		if ($value === null) {
			return null;
		}
		$rec = is_array($value) ? $value['target'] : $value;

		return $branch->getDeferredProjection($rec);
	}

	/**
	 * Resolve scalar bindings into the unified Record context format (fields, sources, values).
	 *
	 * @param array<string, mixed>|null $rowFields
	 * @return array{array<string, FieldNode>, array<int|string, Record>, array<string, mixed>}
	 */
	private function bindScalars(
		LoadBranch $branch,
		Record $record,
		bool $projectScalars,
		?array $occurrence,
		?array $rowFields,
	): array {
		$schema = $branch->getRepresentationSchema();
		$mapping = $branch->getFetchMapping();
		$plan = $mapping->getBranchPlan($branch);
		$links = $occurrence['sources'] ?? [];
		$representedKey = $schema->getRepresentedSourceKey();
		$managed = $branch->isManaged();
		$share = $managed && $branch instanceof RelationLoadBranch;
		$cached = $share ? ($this->sharedSources[spl_object_id($branch)][spl_object_id($record)] ?? null) : null;
		$shared = $cached[0] ?? null;
		$omitted = $cached[1] ?? [];
		$sources = $shared === null ? $links : $links + $shared;

		$fieldBindings = $managed ? [] : ($projectScalars ? $schema->getFields(public: true) : []);
		$values = new MaterializedFields($this->gateway);
		$rawValues = [];
		$computed = [];
		if ($managed && $shared === null) {
			$rawValues[$representedKey] = $record;
		} elseif (! $managed) {
			$sources[$representedKey] = $record;
		}

		foreach ($plan['fields'] as $node) {
			$path = $node->getPath();
			$visible = $projectScalars && $node->isPublic();
			$capture = $managed && $shared === null && ! isset($links[$node->getSourcePathKey()]);
			if (! $visible && ! $capture) {
				continue;
			}
			if ($managed && $shared !== null) {
				continue;
			}

			$sourceKey = $node->getSourcePathKey();
			$fieldName = $node->getFieldName();
			$sourceRecord = $sources[$sourceKey] ?? ($rawValues[$sourceKey] ?? null);
			if ($sourceRecord instanceof Record) {
				if (! $managed && $visible && ! $sourceRecord->has($fieldName)) {
					unset($fieldBindings[$path]);
				}

				continue;
			}
			if (! $mapping->readValue($branch, $record, $sources, $node, $value)) {
				if ($managed) {
					$omitted[$path] = true;
				} elseif ($visible) {
					unset($fieldBindings[$path]);
				}

				continue;
			}
			if ($capture) {
				self::capture($rawValues, $node, $value);
			}
			if (! $managed && $visible) {
				unset($fieldBindings[$path]);
				$computed[$path] = $values->get($node, $value);
			}
		}

		if ($projectScalars) {
			foreach ($plan['expressions'] as $node) {
				$path = $node->getPath();
				if ($occurrence !== null && array_key_exists($path, $occurrence['expressions'])) {
					$value = $occurrence['expressions'][$path];
				} elseif (! $mapping->readValue($branch, $record, $sources, $node, $value)) {
					continue;
				}
				$computed[$path] = $this->expression($node->getExpression(), $value);
			}

			if ($managed && $shared === null && $plan['computed'] !== []) {
				$sources[$representedKey] = $record;
			}
			foreach ($plan['computed'] as $node) {
				$inputs = [];
				foreach ($node->getInputs() as $inputName => $inputField) {
					if (! $mapping->readInput($branch, $record, $sources, $rowFields, $representedKey, $inputField, $inputValue)) {
						throw LoadRuntimeException::missingRecordField($inputName);
					}
					$inputs[$inputName] = $values->get($inputField, $inputValue);
					if ($managed && $shared === null && $inputField->getSelectionPath()) {
						self::capture($rawValues, $inputField, $inputValue);
					}
				}
				$computed[$node->getPath()] = $node->evaluate($inputs);
			}
		}

		if ($managed) {
			if ($shared === null) {
				$resolved = array_diff_key(self::resolveSources($branch, $schema, $links + $rawValues), $links);
				if ($share) {
					$this->sharedSources[spl_object_id($branch)][spl_object_id($record)] = [$resolved, $omitted];
				}
				$sources = $links === [] ? $resolved : $links + $resolved;
			}
			$fieldBindings = $projectScalars ? $schema->getFields(public: true) : [];
			foreach ($fieldBindings as $path => $field) {
				$key = $field->getSourcePathKey();
				if (isset($omitted[$path]) || (isset($sources[$key]) && ! $sources[$key]->has($field->getFieldName()))) {
					unset($fieldBindings[$path]);
				}
			}
		}

		foreach ($fieldBindings as $path => $node) {
			$source = $sources[$node->getSourcePathKey()] ?? null;
			$computed[$path] = $values->get($node, $source?->get($node->getFieldName()));
		}

		/** @var array<int|string, Record> $sources */
		return [$fieldBindings, $sources, $computed];
	}

	/**
	 * @param array<string, mixed> $computed
	 * @param array<string, RelationBinding> $relations
	 * @param HiddenPromotions $promotions
	 */
	private function mergeBoundPromotions(
		array &$computed,
		array &$relations,
		array $promotions,
	): void {
		foreach ($promotions as $name => $entry) {
			$items = $entry['items'];
			$value = $entry['collection'] ? array_values($items) : ($items === [] ? null : reset($items));
			$targetBranch = $entry['branch'];
			if ($targetBranch->getSelection()->getRelationPath()->destination === null) {
				$computed[$name] = $this->extractDeferredProjection($targetBranch, $value);
				$relations[$name] = new RelationBinding(many: $entry['collection'], deferred: true);

				continue;
			}

			$relations[$name] = $this->bindVisibleRelation($targetBranch, $value, $entry['collection']);
		}
	}

	/** @return array<int|string, Record> */
	private static function resolveSources(LoadBranch $branch, RepresentationSchema $schema, array $sources): array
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
				// A flat source can have the same key as an unmatched row in this loader.
				$records[$key] = $source->isFlat()
					? new Record($collection, initialFields: $fields)
					: $branch->ingest($collection, $fields);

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
	 * Extract logical source fields and expressions from a flat executor row.
	 *
	 * @param array<string, mixed> $row
	 * @return array{array<int|string, array<string, mixed>>, array<string, mixed>, array<string, FieldNode>}
	 */
	private function extractFlat(RepresentationSchema $schema, array $row): array
	{
		$sources = [];
		$bindings = $schema->getFields(public: true);
		foreach ($schema->getSources() as $source) {
			foreach ($source->getFields() as $field) {
				$path = $field->getPath();
				if (array_key_exists($path, $row)) {
					self::capture($sources, $field, $row[$path]);
				} else {
					unset($bindings[$path]);
				}
			}
		}

		$computed = [];
		foreach ($schema->getExpressions() as $expression) {
			$path = $expression->getPath();
			if (array_key_exists($path, $row)) {
				$computed[$path] = $this->expression($expression->getExpression(), $row[$path]);
			}
		}

		return [$sources, $computed, $bindings];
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

	/** @internal Keep a single value even when several output paths select the same field. */
	private static function capture(array &$sources, FieldNode $field, mixed $value): void
	{
		$key = $field->getSourcePathKey();
		$name = $field->getFieldName();
		if (isset($sources[$key]) && array_key_exists($name, $sources[$key])) {
			$previous = $sources[$key][$name];
			if ($previous !== $value) {
				throw new RuntimeException("Projection aliases disagree on field '{$name}' of '{$field->getCollectionName()}'.");
			}
		}
		$sources[$key][$name] = $value;
	}

	// ---- Shared hidden promotion helpers ----

	/**
	 * @param ChildValue $value
	 * @return HiddenPromotions
	 */
	private function collectHiddenOutput(
		RelationLoadBranch $branch,
		Record|array|null $value,
	): array {
		if (is_array($value) && array_is_list($value)) {
			$promoted = $this->defaultHiddenPromotions($branch, true);

			foreach ($value as $record) {
				foreach ($this->collectHiddenRecordOutput($branch, $record) as $name => $entry) {
					$promoted[$name]['items'] += $entry['items'];
				}
			}

			return $promoted;
		}

		if ($value === null) {
			return $this->defaultHiddenPromotions($branch);
		}

		return $this->collectHiddenRecordOutput($branch, $value);
	}

	/**
	 * @return HiddenPromotions
	 */
	private function collectHiddenRecordOutput(
		RelationLoadBranch $branch,
		Record|array $item,
	): array {
		$record = is_array($item) ? $item['target'] : $item;
		$promoted = [];

		foreach ($branch->getChildren() as $level) {
			$child = $level->getResult();
			$name = $child->getSelection()->getName();
			$value = $child->getMembers($record);

			if ($child->getSelection()->isVisible()) {
				$items = [];
				foreach (is_array($value) && array_is_list($value) ? $value : ($value === null ? [] : [$value]) as $target) {
					$identity = is_array($target) ? $target['identity'] : $target->getIdentity();
					$items[$identity] ??= $target;
				}
				$promoted[$name] = [
					'branch' => $child,
					'collection' => $child->returnsMany(),
					'items' => $items,
				];

				continue;
			}

			$promoted += $this->collectHiddenOutput($child, $value);
		}

		return $promoted;
	}

	/**
	 * @return HiddenPromotions
	 */
	private function defaultHiddenPromotions(RelationLoadBranch $branch, bool $forceCollection = false): array
	{
		$promoted = [];

		foreach ($branch->getChildren() as $level) {
			$child = $level->getResult();
			$name = $child->getSelection()->getName();

			if ($child->getSelection()->isVisible()) {
				$collection = $forceCollection || $child->returnsMany();
				$promoted[$name] = [
					'branch' => $child,
					'collection' => $collection,
					'items' => [],
				];

				continue;
			}

			$promoted += $this->defaultHiddenPromotions($child, $forceCollection || $child->returnsMany());
		}

		return $promoted;
	}
}
