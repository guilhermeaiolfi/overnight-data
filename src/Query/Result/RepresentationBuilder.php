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
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\RepresentationNodeInterface;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\ValueNodeInterface;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Projects loaded records directly into PHP arrays. For a writable fetch, retain
 * source records and selected values by original mapping path only until attachment.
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

	/** @var WeakMap<object, string>|null */
	private ?WeakMap $positions = null;

	/** @var array<int|string, array{sources: array<int|string, Record>, values: array<string, mixed>, coverage?: array<string, RelationCoverage>}> */
	private array $selections = [];

	/** @var list<array{slice: RecordSlice, coverage: RelationCoverage, members: list<Record>}> */
	private array $slices = [];

	public function __construct(
		private readonly ConversionGateway $gateway,
		private readonly ?RepresentationSchema $schema = null,
	) {
	}

	public function getSchema(): RepresentationSchema
	{
		return $this->schema ?? throw LoadRuntimeException::schemaMissing();
	}

	/**
	 * Remember each occurrence before a parent constructor can reorder its children.
	 * @return Closure(MappingNode, object): void
	 */
	public function onMapped(bool $single = false): Closure
	{
		$this->positions ??= new WeakMap();

		return function (MappingNode $node, object $object) use ($single): void {
			$path = $node->getPath();
			if ($single) {
				$path = $path === '' ? '0' : '0.' . $path;
			}
			if (! isset($this->selections[$path])) {
				return;
			}
			if (isset($this->positions[$object]) && $this->positions[$object] !== $path) {
				throw new RuntimeException('A writable object cannot represent multiple fetched occurrences.');
			}
			$this->positions[$object] = $path;
		};
	}

	private function getPosition(object $dto): string
	{
		return $this->positions[$dto] ?? throw new RuntimeException('Writable result requires a mapped object binding.');
	}

	/** @return array<int|string, Record> */
	public function getSources(object $dto): array
	{
		return $this->selections[$this->getPosition($dto)]['sources'];
	}

	/** @return array<string, mixed> */
	public function getValues(object $dto): array
	{
		return $this->selections[$this->getPosition($dto)]['values'];
	}

	public function getCoverage(object $dto, string $relation): RelationCoverage
	{
		return $this->selections[$this->getPosition($dto)]['coverage'][$relation] ?? RelationCoverage::Unknown;
	}

	/** @return list<array{slice: RecordSlice, coverage: RelationCoverage, members: list<Record>}> */
	public function getSlices(): array
	{
		return $this->slices;
	}

	/** @return iterable<Record> Confirmed sources, including selected rows with no DTO property. */
	public function getRecords(): iterable
	{
		$records = [];
		foreach ($this->selections as $selection) {
			foreach ($selection['sources'] as $record) {
				$records[spl_object_id($record)] = $record;
			}
		}
		// A loader can confirm a link without finding a visible destination.
		foreach ($this->slices as $slice) {
			foreach ($slice['members'] as $record) {
				$records[spl_object_id($record)] = $record;
			}
		}

		return $records;
	}

	/** @param array<array-key, mixed> $items */
	public function validateMembers(object $dto, string $name, bool $many, array $items): void
	{
		$prefix = $this->getPosition($dto) . '.' . $name;
		$expected = [];
		if ($many) {
			for ($i = 0; isset($this->selections[$prefix . '.' . $i]); ++$i) {
				$expected[$prefix . '.' . $i] = true;
			}
		} elseif (isset($this->selections[$prefix])) {
			$expected[$prefix] = true;
		}
		if (count($items) !== count($expected)) {
			throw new RuntimeException("Writable relation '{$name}' must retain all mapped items.");
		}
		foreach ($items as $item) {
			$key = is_object($item) ? ($this->positions[$item] ?? null) : null;
			if ($key === null || ! isset($expected[$key])) {
				throw new RuntimeException("Writable relation '{$name}' must retain each mapped object exactly once.");
			}
			unset($expected[$key]);
		}
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @return iterable<int, array<string, mixed>>
	 */
	public function bindFlat(RootLoadBranch $root, array $rows): iterable
	{
		$schema = $this->getSchema();

		try {
			foreach ($rows as $index => $row) {
				[$sources, $computed, $bindings] = $this->extractFlat($schema, $row);
				$records = self::resolveSources($root, $schema, $sources);
				$values = new MaterializedFields($this->gateway);
				foreach ($bindings as $path => $field) {
					$computed[$path] = $values->get($field, $row[$path]);
				}
				$this->selections[$index] = ['sources' => $records, 'values' => $computed];

				yield self::materializeValues($schema->getNodes(), $computed);
			}
		} catch (Throwable $failure) {
			$root->releaseSelections();

			throw $failure;
		}
	}

	/**
	 * Flat joins retain every raw row. Loaded relations already have ordered root records.
	 * @param list<array<string, mixed>>|null $rawRows
	 * @return iterable<int, array<string, mixed>>
	 */
	public function processRoot(RootLoadBranch $root, ?array $rawRows): iterable
	{
		$columns = $root->getFetchMapping()->getColumns($root);

		try {
			foreach ($rawRows ?? $root->getRecords() as $index => $item) {
				$fields = null;
				$record = $item;
				if (is_array($item)) {
					[$fields, $extras] = $columns->extract($item);
					$record = $root->ingest($root->getCollection(), $fields);
					$root->setExtras($record, $extras);
				}

				yield $this->project($root, $record, $root->isManaged() ? (string) $index : null, rowFields: $fields);
			}
		} finally {
			$this->sharedSources = [];
			$root->releaseSelections();
		}
	}

	/**
	 * @param array<string, RepresentationNodeInterface> $nodes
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

	public function project(
		LoadBranch $branch,
		Record $record,
		?string $position = null,
		bool $projectScalars = true,
		?array $occurrence = null,
		?array $rowFields = null,
	): array {
		$schema = $branch->getRepresentationSchema();
		[$sources, $computed] = $this->bindScalars($branch, $record, $projectScalars, $occurrence, $rowFields);
		if ($position !== null) {
			$this->selections[$position] = ['sources' => $sources, 'values' => $computed];
		}

		$public = self::materializeValues($schema->getNodes(), $computed);
		foreach ($branch->getChildren() as $level) {
			$child = $level->getResult();
			$name = $child->getSelection()->getName();
			$value = $child->getMembers($record);
			if ($child->getSelection()->isVisible()) {
				if ($position !== null) {
					$this->selections[$position]['coverage'][$name] = $level->getCoverage($record);
					array_push($this->slices, ...$level->getSlices($record));
				}
				$public[$name] = $this->projectRelation($child, $value, $child->returnsMany(), $position === null ? null : $position . '.' . $name);

				continue;
			}

			foreach ($this->collectHiddenOutput($child, $value) as $alias => $entry) {
				$items = $entry['items'];
				$promoted = $entry['collection'] ? array_values($items) : ($items === [] ? null : reset($items));
				$public[$alias] = $this->projectRelation($entry['branch'], $promoted, $entry['collection'], null);
			}
		}

		return $public;
	}

	/** @param ChildValue $value */
	private function projectRelation(RelationLoadBranch $branch, Record|array|null $value, bool $many, ?string $position): mixed
	{
		$items = is_array($value) && array_is_list($value) ? $value : ($value === null ? [] : [$value]);
		$rows = [];
		foreach ($items as $index => $item) {
			$record = is_array($item) ? $item['target'] : $item;
			$rows[] = $branch->getSelection()->getRelationPath()->destination === null
				? $branch->getDeferredProjection($record)
				: $this->project(
					$branch,
					$record,
					$position !== null && $many ? $position . '.' . $index : $position,
					$branch->getSelection()->isSelected(),
					is_array($item) ? $item : null,
				);
		}

		return $many ? $rows : ($rows[0] ?? null);
	}

	/**
	 * Resolve source records and materialize the selected PHP values once per occurrence.
	 *
	 * @param array<string, mixed>|null $rowFields
	 * @return array{array<int|string, Record>, array<string, mixed>}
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
			// A repeated root may share its record but omit a field in this particular row.
			if ($rowFields !== null && $node->getSourcePathKey() === $representedKey && ! array_key_exists($node->getFieldName(), $rowFields)) {
				continue;
			}
			$source = $sources[$node->getSourcePathKey()] ?? null;
			$computed[$path] = $values->get($node, $source?->get($node->getFieldName()));
		}

		/** @var array<int|string, Record> $sources */
		return [$sources, $computed];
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
