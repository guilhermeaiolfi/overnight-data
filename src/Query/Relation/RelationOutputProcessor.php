<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Result\FetchedRow;
use ON\Data\Record\Record;
use ON\Data\Schema\AbstractRelationNode;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationSchema;
use stdClass;
use Throwable;

/**
 * Binds unified contextual selections onto loaded Records and materializes
 * public arrays exclusively through {@see Record::has()} and {@see Record::get()}.
 *
 * External non-store producers can still request {@see FetchedRow} trees through
 * {@see processRoot()}, exported directly from the bound selections.
 *
 * @phpstan-type Placement array{target: Record, identity: string, sources: array<string, Record>, expressions: array}
 * @phpstan-type ChildValue Record|Placement|list<Record|Placement>|null
 * @phpstan-type HiddenPromotion array{branch: Load, collection: bool, items: array<int|string, Record|array>}
 * @phpstan-type HiddenPromotions array<string, HiddenPromotion>
 */
final class RelationOutputProcessor
{
	/** @var array<int, array<int, array{array<int|string, Record>, array<string, true>}>> Branch and target to resolved shared sources and omitted field paths. */
	private array $sharedSources = [];

	/** @var array<int, array<int, true>> Branch and starting record already bound under branch readContext. */
	private array $bound = [];

	/** @var array<int, array<int, array<string, mixed>>> Shared non-occurrence child cache (contextId => recordId => array). */
	private array $materialized = [];

	/** @var array<int, true> Contexts eligible for repeat materialization caching (shared non-occurrence child branches). */
	private array $cacheableContexts = [];

	/** @var array<int, bool> Whether a branch or its descendants contain a ComputedNode. */
	private array $hasComputed = [];

	/**
	 * Bind contextual selections for flat managed rows that skipped relation assembly
	 * and stream materialized public arrays without constructing FetchedRow trees.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @param list<array{Record, object}> $roots Populated before each row is yielded.
	 * @return iterable<int, array<string, mixed>>
	 */
	public function bindFlat(RootLoadBranch $root, RepresentationSchema $schema, array $rows, array &$roots): iterable
	{
		$read = $root->read;
		$representedKey = $schema->getRepresentedSourceKey();
		$defaultCtx = $root->readContext();

		try {
			foreach ($rows as $row) {
				[$sources, $computed, $bindings] = FetchedRow::extractFlat($schema, $row);
				$records = FetchedRow::resolveSources($read, $schema, $sources);
				$record = $records[$representedKey];
				$entry = [
					'fields' => $bindings,
					'sources' => $records,
				];
				if ($computed !== []) {
					$entry['values'] = $computed;
				}

				$ctx = $defaultCtx;
				$existing = $record->context($ctx);
				if ($existing !== null && $existing !== $entry) {
					$ctx = new stdClass();
				}
				$record->setContext($ctx, $entry);
				$roots[] = [$record, $ctx];

				yield $this->materialize($schema, $record, $ctx);
			}
		} catch (Throwable $failure) {
			$root->releaseSelections();

			throw $failure;
		}
	}

	/**
	 * Bind contextual selections on loaded records and stream materialized public rows.
	 *
	 * - Managed reads pass `$roots` and keep selections alive until the caller releases them after attach().
	 * - Detached reads omit `$roots` and release temporary selections as rows stream and on exit.
	 * - External non-store writable handlers pass `$fetched` to export FetchedRow trees from the bound selections.
	 *
	 * Flat joins retain every raw row. With relation attachments the loaders
	 * have already folded the rows into ordered root records.
	 *
	 * @param list<array<string, mixed>>|null $rawRows
	 * @param list<FetchedRow>|null $fetched Populated before each row is yielded when requested.
	 * @param list<array{Record, object}>|null $roots Populated before each row is yielded when requested.
	 * @return iterable<int, array<string, mixed>>
	 */
	public function processRoot(
		RootLoadBranch $root,
		?array $rawRows,
		?array &$fetched = null,
		?array &$roots = null,
	): iterable {
		$schema = $root->getRepresentationSchema();
		$release = $roots === null;
		$columns = $root->getFetchMapping()->columnsFor($root);

		try {
			foreach ($rawRows ?? $root->getRecords() as $item) {
				$fields = null;
				$record = $item;
				if (is_array($item)) {
					[$fields, $extras] = $columns->extract($item);
					$record = $root->read->add($root->getCollection(), $fields);
					if ($extras !== []) {
						$record->setContext($root->context(), ['extras' => $extras]);
					} elseif ($record->context($root->context()) !== null) {
						$record->setContext($root->context(), null);
					}
				}

				[$start, $ctx] = $this->bindLevelRecord($root, $record, projectScalars: true, promotionParent: 'root', rowFields: $fields);
				if ($roots !== null) {
					$roots[] = [$start, $ctx];
				}
				if ($fetched !== null) {
					$fetched[] = $this->exportFetchedRow($root, $start, $ctx);
				}

				$public = $this->materialize($schema, $start, $ctx);
				if ($release) {
					$this->releaseDetachedContexts($start, $ctx);
				}

				yield $public;
			}
		} catch (Throwable $failure) {
			$release = true;

			throw $failure;
		} finally {
			$this->sharedSources = $this->bound = $this->materialized = $this->cacheableContexts = $this->hasComputed = [];
			if ($release) {
				$root->releaseSelections();
			}
		}
	}

	/**
	 * Materialize a public array exclusively from RepresentationSchema + Record::has() / Record::get().
	 *
	 * @return array<string, mixed>
	 */
	public function materialize(RepresentationSchema $schema, Record $record, object $context): array
	{
		$ctxId = spl_object_id($context);
		$recId = spl_object_id($record);
		$cacheable = isset($this->cacheableContexts[$ctxId]);
		if ($cacheable && isset($this->materialized[$ctxId][$recId])) {
			return $this->materialized[$ctxId][$recId];
		}

		$entry = $record->context($context);
		if ($entry === null) {
			return [];
		}

		$public = [];
		$groups = $schema->getGroupedPaths();

		foreach ($schema->getBindings() as $path => $node) {
			if ($node instanceof AbstractRelationNode) {
				continue;
			}
			if ($node instanceof FieldNode && $node->isImplicit()) {
				continue;
			}
			if ($node instanceof ObjectNode) {
				$value = [];
			} elseif (! $record->has($path, $context)) {
				continue;
			} else {
				$value = $record->get($path, $context);
			}

			if (! isset($groups[$path])) {
				$public[$path] = $value;

				continue;
			}
			$group = &$public;
			foreach ($groups[$path] as $segment) {
				$group = &$group[$segment];
			}
			$group = $value;
			unset($group);
		}

		foreach ($entry['relations'] ?? [] as $name => $rel) {
			$public[$name] = ($rel['deferred'] ?? false)
				? $record->get($name, $context)
				: $this->materializeRelation($record, $context, $name, $rel);
		}

		if ($cacheable) {
			$this->materialized[$ctxId][$recId] = $public;
		}

		return $public;
	}

	private function releaseDetachedContexts(Record $record, object $context): void
	{
		if (isset($this->cacheableContexts[spl_object_id($context)])) {
			return;
		}
		$entry = $record->context($context);
		$record->setContext($context, null);
		foreach ($entry['relations'] ?? [] as $rel) {
			if ($rel['deferred'] ?? false) {
				continue;
			}
			$defaultCtx = $rel['context'];
			$contexts = $rel['contexts'] ?? null;
			foreach ($rel['members'] as $index => $child) {
				$this->releaseDetachedContexts($child, $contexts[$index] ?? $defaultCtx);
			}
		}
	}

	/**
	 * @param array{members: list<Record>, singular: bool, context: object, contexts?: list<object>, schema: RepresentationSchema} $rel
	 */
	private function materializeRelation(Record $record, object $context, string $path, array $rel): mixed
	{
		$value = $record->get($path, $context);
		if ($value === null) {
			return null;
		}
		$childSchema = $rel['schema'];
		if ($value instanceof Record) {
			$childContext = $rel['contexts'][0] ?? $rel['context'];

			return $this->materialize($childSchema, $value, $childContext);
		}
		$items = [];
		foreach ($value as $index => $child) {
			$childContext = $rel['contexts'][$index] ?? $rel['context'];
			$items[] = $this->materialize($childSchema, $child, $childContext);
		}

		return $items;
	}

	/**
	 * @return array{Record, object}
	 */
	private function bindLevelRecord(
		LoadBranch $branch,
		Record $record,
		bool $projectScalars,
		string $promotionParent,
		?array $occurrence = null,
		?array $rowFields = null,
	): array {
		$startingRecord = ($occurrence !== null && isset($occurrence['sources']['']))
			? $occurrence['sources']['']
			: $record;
		$branchContext = $branch->readContext();
		$branchId = spl_object_id($branch);
		$startId = spl_object_id($startingRecord);
		$computes = $this->branchHasComputed($branch);

		if ($rowFields === null && ! $computes && $occurrence === null && isset($this->bound[$branchId][$startId])) {
			return [$startingRecord, $branchContext];
		}

		[$fieldBindings, $sources, $computed] = $this->bindScalars($branch, $record, $projectScalars, $occurrence);
		if ($rowFields !== null) {
			// A repeated root shares its record, but each flat result owns its selection.
			$rootKey = $branch->getRepresentationSchema()->getRepresentedSourceKey();
			foreach ($fieldBindings as $path => [$key, $field]) {
				if ($key === $rootKey && ! array_key_exists($field, $rowFields)) {
					unset($fieldBindings[$path]);
				}
			}
		}
		$relations = [];

		foreach ($branch->getChildren() as $level) {
			$child = $level->result;
			$name = $child->selection->getName();
			if ($child->selection->isVisible()) {
				$value = $child->members($record);
				if ($child->selection->getRelationPath()->destination === null) {
					$computed[$name] = $this->extractDeferredProjection($child, $value);
					$relations[$name] = [
						'deferred' => true,
						'singular' => ! $child->returnsMany(),
						'coverage' => $child->coverage($record),
					];

					continue;
				}
				$relations[$name] = $this->bindVisibleRelation($child, $value, $child->returnsMany(), $child->coverage($record));

				continue;
			}

			$this->mergeBoundPromotions(
				$branch->getRepresentationSchema(),
				$fieldBindings,
				$computed,
				$relations,
				$this->collectHiddenOutput($child, $child->members($record)),
				$promotionParent,
			);
		}

		$entry = [
			'fields' => $fieldBindings,
			'sources' => $sources,
		];
		if ($computed !== []) {
			$entry['values'] = $computed;
		}
		if ($relations !== []) {
			$entry['relations'] = $relations;
		}

		$ctx = $branchContext;
		$existing = $startingRecord->context($ctx);
		if ($existing !== null && ($rowFields !== null || $computes || $existing !== $entry)) {
			$ctx = new stdClass();
		}
		$startingRecord->setContext($ctx, $entry);
		if ($ctx === $branchContext && $rowFields === null && ! $computes && $occurrence === null && $branch instanceof Load) {
			$this->bound[$branchId][$startId] = true;
			$this->cacheableContexts[spl_object_id($ctx)] = true;
		}

		return [$startingRecord, $ctx];
	}

	private function branchHasComputed(LoadBranch $branch): bool
	{
		$id = spl_object_id($branch);
		if (isset($this->hasComputed[$id])) {
			return $this->hasComputed[$id];
		}
		foreach ($branch->getRepresentationSchema()->getBindings() as $node) {
			if ($node instanceof ComputedNode) {
				return $this->hasComputed[$id] = true;
			}
		}
		foreach ($branch->getChildren() as $level) {
			if ($level->result->selection->getRelationPath()->destination !== null && $this->branchHasComputed($level->result)) {
				return $this->hasComputed[$id] = true;
			}
		}

		return $this->hasComputed[$id] = false;
	}

	/**
	 * @param ChildValue $value
	 * @return array{members: list<Record>, singular: bool, context: object, schema: RepresentationSchema, coverage?: RelationLoadKnowledge, contexts?: list<object>}
	 */
	private function bindVisibleRelation(
		Load $branch,
		Record|array|null $value,
		bool $many,
		?RelationLoadKnowledge $coverage = null,
	): array {
		$defaultCtx = $branch->readContext();
		$members = [];
		$contexts = [];
		$hasCustomContext = false;

		$items = is_array($value) && array_is_list($value) ? $value : ($value === null ? [] : [$value]);
		foreach ($items as $item) {
			[$childStart, $childCtx] = $this->bindVisibleItem($branch, $item);
			$members[] = $childStart;
			$contexts[] = $childCtx;
			if ($childCtx !== $defaultCtx) {
				$hasCustomContext = true;
			}
		}

		$entry = [
			'members' => $members,
			'singular' => ! $many,
			'context' => $defaultCtx,
			'schema' => $branch->getRepresentationSchema(),
		];
		if ($coverage !== null) {
			$entry['coverage'] = $coverage;
		}
		if ($hasCustomContext) {
			$entry['contexts'] = $contexts;
		}

		return $entry;
	}

	/**
	 * @param Record|Placement $item
	 * @return array{Record, object}
	 */
	private function bindVisibleItem(Load $branch, Record|array $item): array
	{
		$record = is_array($item) ? $item['target'] : $item;

		return $this->bindLevelRecord(
			$branch,
			$record,
			projectScalars: $branch->selection->isSelected(),
			promotionParent: $this->promotionPath($branch),
			occurrence: is_array($item) ? $item : null,
		);
	}

	/**
	 * @param ChildValue $value
	 */
	private function extractDeferredProjection(Load $branch, Record|array|null $value): mixed
	{
		if (is_array($value) && array_is_list($value)) {
			$out = [];
			foreach ($value as $item) {
				$rec = is_array($item) ? $item['target'] : $item;
				$out[] = $rec->context($branch->context())['projection'] ?? null;
			}

			return $out;
		}
		if ($value === null) {
			return null;
		}
		$rec = is_array($value) ? $value['target'] : $value;

		return $rec->context($branch->context())['projection'] ?? null;
	}

	/**
	 * Resolve scalar bindings into the unified Record context format (fields, sources, values).
	 *
	 * @return array{array<string, array{int|string, string}>, array<int|string, Record>, array<string, mixed>}
	 */
	private function bindScalars(
		LoadBranch $branch,
		Record $record,
		bool $projectScalars,
		?array $occurrence,
	): array {
		$schema = $branch->getRepresentationSchema();
		$links = $occurrence['sources'] ?? [];
		$representedKey = $schema->getRepresentedSourceKey();
		$managed = $branch->managed;
		$share = $managed && $branch instanceof Load;
		$cached = $share ? ($this->sharedSources[spl_object_id($branch)][spl_object_id($record)] ?? null) : null;
		$shared = $cached[0] ?? null;
		$omitted = $cached[1] ?? [];
		$sources = $shared === null ? $links : $links + $shared;

		$fieldBindings = $managed ? [] : ($projectScalars ? $schema->fieldBindings() : []);
		$rawValues = [];
		$computed = [];
		if ($managed && $shared === null) {
			$rawValues[$representedKey] = $record;
		} elseif (! $managed) {
			$sources[$representedKey] = $record;
		}

		foreach ($schema->getBindings() as $path => $node) {
			if ($node instanceof AbstractRelationNode || $node instanceof ObjectNode) {
				continue;
			}
			$visible = $projectScalars && ! ($node instanceof FieldNode && $node->isImplicit());
			$capture = $managed && $shared === null && $node instanceof FieldNode && ! isset($links[$node->getSourcePathKey()]);
			if (! $visible && ! $capture) {
				continue;
			}

			if ($occurrence !== null && array_key_exists($path, $occurrence['expressions'])) {
				$computed[$path] = $occurrence['expressions'][$path];

				continue;
			}
			if ($node instanceof ComputedNode) {
				$inputs = [];
				foreach ($node->inputs() as $name) {
					if (! $branch->readField($record, $name, $input)) {
						throw LoadRuntimeException::missingRecordField($name);
					}
					$inputs[$name] = $input;
				}
				$computed[$path] = $node->evaluate($inputs);

				continue;
			}

			if ($node instanceof FieldNode) {
				if ($managed && $shared !== null) {
					continue;
				}
				$sourceKey = $node->getSourcePathKey();
				$fieldName = $node->getFieldName();
				$sourceRecord = $sources[$sourceKey] ?? ($rawValues[$sourceKey] ?? null);
				if ($sourceRecord instanceof Record) {
					if (! $managed && $visible && (! $branch->read->has($sourceRecord, $fieldName) || ! $sourceRecord->has($fieldName))) {
						unset($fieldBindings[$path]);
					}

					continue;
				}
				if (! $branch->getFetchMapping()->readValue($branch, $record, $sources, $node, $value)) {
					if ($managed) {
						$omitted[$path] = true;
					} elseif ($visible) {
						unset($fieldBindings[$path]);
					}

					continue;
				}
				if ($capture) {
					FetchedRow::capture($rawValues, $node, $value);
				}
				if (! $managed && $visible) {
					unset($fieldBindings[$path]);
					$computed[$path] = $value;
				}

				continue;
			}

			// ExpressionNode
			if ($branch->getFetchMapping()->readValue($branch, $record, $sources, $node, $value)) {
				$computed[$path] = $value;
			}
		}

		if ($managed) {
			if ($shared === null) {
				$resolved = array_diff_key(FetchedRow::resolveSources($branch->read, $schema, $links + $rawValues), $links);
				if ($share) {
					$this->sharedSources[spl_object_id($branch)][spl_object_id($record)] = [$resolved, $omitted];
				}
				$sources = $links === [] ? $resolved : $links + $resolved;
			}
			$fieldBindings = $projectScalars ? FetchedRow::observedBindings($branch->read, $schema, $sources) : [];
			if ($omitted !== []) {
				$fieldBindings = array_diff_key($fieldBindings, $omitted);
			}
		}

		/** @var array<int|string, Record> $sources */
		return [$fieldBindings, $sources, $computed];
	}

	/**
	 * @param array<string, array{int|string, string}> $fieldBindings
	 * @param array<string, mixed> $computed
	 * @param array<string, array<string, mixed>> $relations
	 * @param HiddenPromotions $promotions
	 */
	private function mergeBoundPromotions(
		RepresentationSchema $schema,
		array $fieldBindings,
		array &$computed,
		array &$relations,
		array $promotions,
		string $parentPath,
	): void {
		foreach ($promotions as $name => $entry) {
			if (
				isset($fieldBindings[$name])
				|| array_key_exists($name, $computed)
				|| isset($relations[$name])
				|| ($schema->getBindings()[$name] ?? null) instanceof ObjectNode
			) {
				throw RelationSelectionException::ambiguousPromotion($parentPath, $name);
			}

			$items = $entry['items'];
			$value = $entry['collection'] ? array_values($items) : ($items === [] ? null : reset($items));
			$targetBranch = $entry['branch'];
			if ($targetBranch->selection->getRelationPath()->destination === null) {
				$computed[$name] = $this->extractDeferredProjection($targetBranch, $value);
				$relations[$name] = [
					'deferred' => true,
					'singular' => ! $entry['collection'],
				];

				continue;
			}

			$relations[$name] = $this->bindVisibleRelation($targetBranch, $value, $entry['collection']);
		}
	}

	// ---- External (non-store) FetchedRow export adapter ----

	/**
	 * Export a logical (or record-backed when managed) FetchedRow tree from
	 * contextual selections already bound by {@see bindLevelRecord()}.
	 */
	private function exportFetchedRow(LoadBranch $branch, Record $start, object $ctx): FetchedRow
	{
		$entry = $start->context($ctx) ?? [];
		$schema = $branch->getRepresentationSchema();
		$representedKey = $schema->getRepresentedSourceKey();
		$entrySources = $entry['sources'] ?? [];

		if ($branch->managed) {
			$sources = $entrySources;
			$fieldBindings = $entry['fields'];
			$computed = array_diff_key($entry['values'] ?? [], $entry['relations'] ?? []);
		} else {
			$record = $entrySources[$representedKey];
			$links = [];
			foreach ($entrySources as $key => $sourceRecord) {
				if ($key !== $representedKey) {
					$links[$key] = $branch->fields($sourceRecord);
				}
			}

			$values = [];
			foreach ($schema->getBindings() as $node) {
				if (! $node instanceof FieldNode || isset($links[$node->getSourcePathKey()])) {
					continue;
				}
				if ($node->isPublic() && $node->getSourcePathKey() === $representedKey && ! isset($entry['fields'][$node->getPath()])) {
					continue;
				}
				if ($branch->getFetchMapping()->readValue($branch, $record, $entrySources, $node, $value)) {
					FetchedRow::capture($values, $node, $value);
				}
			}
			$sources = $links === [] ? $values : $links + $values;
			$fieldBindings = null;

			$computed = [];
			if (($entry['values'] ?? []) !== []) {
				$bindings = $schema->getBindings();
				foreach ($entry['values'] as $path => $value) {
					$node = $bindings[$path] ?? null;
					if ($node !== null && ! $node instanceof FieldNode && ! $node instanceof ObjectNode && ! $node instanceof AbstractRelationNode) {
						$computed[$path] = $value;
					}
				}
			}
		}

		$relations = [];
		$coverage = [];
		foreach ($entry['relations'] ?? [] as $name => $rel) {
			$coverage[$name] = $rel['coverage'] ?? RelationLoadKnowledge::Unknown;
			if ($rel['deferred'] ?? false) {
				$relations[$name] = $rel['singular']
					? null
					: array_fill(0, count($entry['values'][$name] ?? []), null);

				continue;
			}
			$childBranch = $this->findRelationBranch($branch, $name) ?? $branch->child($name);
			$defaultCtx = $rel['context'];
			$contexts = $rel['contexts'] ?? null;
			if ($rel['singular']) {
				$child = $rel['members'][0] ?? null;
				$relations[$name] = $child === null
					? null
					: $this->exportFetchedRow($childBranch, $child, $contexts[0] ?? $defaultCtx);
			} else {
				$children = [];
				foreach ($rel['members'] as $index => $child) {
					$children[] = $this->exportFetchedRow($childBranch, $child, $contexts[$index] ?? $defaultCtx);
				}
				$relations[$name] = $children;
			}
		}

		return new FetchedRow(
			$sources,
			$relations,
			coverage: $coverage,
			computed: $computed,
			fieldBindings: $fieldBindings,
		);
	}

	private function findRelationBranch(LoadBranch $branch, string $name): ?Load
	{
		foreach ($branch->getChildren() as $level) {
			$child = $level->result;
			if ($child->selection->isVisible()) {
				if ($child->selection->getName() === $name) {
					return $child;
				}
			} elseif (($promoted = $this->findRelationBranch($child, $name)) !== null) {
				return $promoted;
			}
		}

		return null;
	}

	// ---- Shared hidden promotion helpers ----

	/**
	 * @param ChildValue $value
	 * @return HiddenPromotions
	 */
	private function collectHiddenOutput(
		Load $branch,
		Record|array|null $value,
	): array {
		if (is_array($value) && array_is_list($value)) {
			$promoted = $this->defaultHiddenPromotions($branch, true);

			foreach ($value as $record) {
				$this->mergeHiddenCollectionPromotions(
					$promoted,
					$this->collectHiddenRecordOutput($branch, $record),
				);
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
		Load $branch,
		Record|array $item,
	): array {
		$record = is_array($item) ? $item['target'] : $item;
		$promoted = [];

		foreach ($branch->getChildren() as $level) {
			$child = $level->result;
			$name = $child->selection->getName();
			$value = $child->members($record);

			if ($child->selection->isVisible()) {
				$items = [];
				foreach (is_array($value) && array_is_list($value) ? $value : ($value === null ? [] : [$value]) as $target) {
					$identity = is_array($target) ? $target['identity'] : spl_object_id($target);
					$items[$identity] ??= $target;
				}
				$promoted[$name] = [
					'branch' => $child,
					'collection' => $child->returnsMany(),
					'items' => $items,
				];

				continue;
			}

			$this->mergeHiddenNameMaps(
				$promoted,
				$this->collectHiddenOutput($child, $value),
				$this->promotionPath($branch),
			);
		}

		return $promoted;
	}

	/**
	 * @return HiddenPromotions
	 */
	private function defaultHiddenPromotions(Load $branch, bool $forceCollection = false): array
	{
		$promoted = [];

		foreach ($branch->getChildren() as $level) {
			$child = $level->result;
			$name = $child->selection->getName();

			if ($child->selection->isVisible()) {
				$collection = $forceCollection || $child->returnsMany();
				$promoted[$name] = [
					'branch' => $child,
					'collection' => $collection,
					'items' => [],
				];

				continue;
			}

			foreach ($this->defaultHiddenPromotions($child, $forceCollection || $child->returnsMany()) as $childName => $entry) {
				if (isset($promoted[$childName]) && $promoted[$childName]['branch'] !== $entry['branch']) {
					throw RelationSelectionException::ambiguousPromotion($this->promotionPath($branch), $childName);
				}

				$promoted[$childName] = $entry;
			}
		}

		return $promoted;
	}

	/**
	 * @param HiddenPromotions $target
	 * @param HiddenPromotions $incoming
	 */
	private function mergeHiddenNameMaps(array &$target, array $incoming, string $parentPath): void
	{
		foreach ($incoming as $name => $entry) {
			if (isset($target[$name]) && $target[$name]['branch'] !== $entry['branch']) {
				throw RelationSelectionException::ambiguousPromotion($parentPath, $name);
			}

			$target[$name] = $entry;
		}
	}

	/**
	 * @param HiddenPromotions $target
	 * @param HiddenPromotions $incoming
	 */
	private function mergeHiddenCollectionPromotions(
		array &$target,
		array $incoming,
	): void {
		foreach ($incoming as $name => $entry) {
			$branch = $entry['branch'];

			if (! isset($target[$name])) {
				$target[$name] = [
					'branch' => $branch,
					'collection' => true,
					'items' => [],
				];
			} elseif ($target[$name]['branch'] !== $branch) {
				throw RelationSelectionException::ambiguousPromotion($this->promotionPath($branch), $name);
			}

			$target[$name]['items'] += $entry['items'];
		}
	}

	private function promotionPath(Load $branch): string
	{
		return implode('.', $branch->selection->getPath());
	}
}
