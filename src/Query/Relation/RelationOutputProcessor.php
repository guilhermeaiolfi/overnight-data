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

/**
 * Binds unified contextual selections onto loaded Records and materializes
 * public arrays exclusively through {@see Record::has()} and {@see Record::get()}.
 *
 * External non-store producers can still request {@see FetchedRow} trees through
 * {@see processRoot()}.
 *
 * @phpstan-type Placement array{target: Record, identity: string, sources: array<string, Record>, expressions: array}
 * @phpstan-type ChildValue Record|Placement|list<Record|Placement>|null
 * @phpstan-type HiddenPromotion array{branch: Load, collection: bool, items: array<int|string, Record|array>}
 * @phpstan-type HiddenPromotions array<string, HiddenPromotion>
 */
final class RelationOutputProcessor
{
	/** @var array<int, array<int, array<int|string, Record|array<string, mixed>>>> Branch and target to resolved shared sources. */
	private array $sharedSources = [];

	/** @var array<int, array<int, true>> Branch and starting record already bound under branch readContext. */
	private array $bound = [];

	/** @var array<int, array<int, array<string, mixed>>> Shared non-occurrence child cache (contextId => recordId => array). */
	private array $materialized = [];

	/** @var array<int, true> Contexts eligible for repeat materialization caching (shared non-occurrence child branches). */
	private array $cacheableContexts = [];

	/** @var array<int, bool> Whether a branch or its descendants contain a ComputedNode. */
	private array $hasComputed = [];

	private bool $includeSources = false;

	/**
	 * Bind contextual selections on managed records and stream materialized public rows
	 * without constructing FetchedRow trees. Caller releases selections after attachment.
	 *
	 * @param list<array<string, mixed>>|null $rawRows
	 * @param list<array{Record, object}> $roots Populated before each row is yielded.
	 * @return iterable<int, array<string, mixed>>
	 */
	public function bindRoot(RootLoadBranch $root, ?array $rawRows, array &$roots): iterable
	{
		$this->includeSources = true;
		$schema = $root->getRepresentationSchema();

		try {
			foreach ($rawRows ?? $root->getRecords() as $item) {
				$isRaw = is_array($item);
				$record = $item;
				if ($isRaw) {
					[$fields, $extras] = $root->getFetchMapping()->splitValues($root, $root->extractRow($item));
					$record = $root->read->add($root->getCollection(), $fields);
					if ($extras !== []) {
						$record->setContext($root->context(), ['extras' => $extras]);
					}
				}
				[$start, $ctx] = $this->bindLevelRecord($root, $record, projectScalars: true, promotionParent: 'root', forceOwnContext: $isRaw);
				$roots[] = [$start, $ctx];

				yield $this->materialize($schema, $start, $ctx);
			}
		} finally {
			$this->sharedSources = $this->bound = $this->materialized = $this->cacheableContexts = $this->hasComputed = [];
		}
	}

	/**
	 * Flat joins retain every raw row. With relation attachments the loaders
	 * have already folded the rows into ordered root records.
	 *
	 * @param list<array<string, mixed>>|null $rawRows
	 * @param list<FetchedRow>|null $fetched
	 * @return iterable<int, array<string, mixed>>
	 */
	public function processRoot(RootLoadBranch $root, ?array $rawRows, ?array &$fetched): iterable
	{
		$this->includeSources = $fetched !== null;
		$schema = $root->getRepresentationSchema();

		try {
			foreach ($rawRows ?? $root->getRecords() as $item) {
				$isRaw = is_array($item);
				$record = $item;
				if ($isRaw) {
					[$fields, $extras] = $root->getFetchMapping()->splitValues($root, $root->extractRow($item));
					$record = $root->read->add($root->getCollection(), $fields);
					if ($extras !== []) {
						$record->setContext($root->context(), ['extras' => $extras]);
					}
				}
				if ($fetched !== null) {
					$row = $this->projectExternalLevelRecord($root, $record, projectScalars: true, promotionParent: 'root');
					$fetched[] = $row['fetched'];

					yield $row['public'];
				} else {
					[$start, $ctx] = $this->bindLevelRecord($root, $record, projectScalars: true, promotionParent: 'root', forceOwnContext: $isRaw);
					$public = $this->materialize($schema, $start, $ctx);
					$this->releaseDetachedContexts($start, $ctx);

					yield $public;
				}
			}
		} finally {
			$this->sharedSources = $this->bound = $this->materialized = $this->cacheableContexts = $this->hasComputed = [];
			$root->releaseSelections();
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
			if ($rel['deferred'] ?? false) {
				$public[$name] = $record->get($name, $context);

				continue;
			}
			$public[$name] = $this->materializeRelation($record, $context, $name, $rel);
		}

		foreach ($entry['deferred'] ?? [] as $name => $_) {
			$public[$name] = $record->get($name, $context);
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
		bool $forceOwnContext = false,
	): array {
		$startingRecord = ($occurrence !== null && isset($occurrence['sources']['']))
			? $occurrence['sources']['']
			: $record;
		$branchContext = $branch->readContext();
		$branchId = spl_object_id($branch);
		$startId = spl_object_id($startingRecord);
		$computes = $this->branchHasComputed($branch);

		if (! $forceOwnContext && ! $computes && $occurrence === null && isset($this->bound[$branchId][$startId])) {
			return [$startingRecord, $branchContext];
		}

		[$fieldBindings, $sources, $computed] = $this->bindScalars($branch, $record, $projectScalars, $occurrence);
		$relations = [];
		$deferred = [];

		foreach ($branch->getChildren() as $level) {
			$child = $level->result;
			$name = $child->selection->getName();
			if ($child->selection->isVisible()) {
				$value = $child->members($record);
				if ($child->selection->getRelationPath()->destination === null) {
					$computed[$name] = $this->extractDeferredProjection($child, $value);
					$deferred[$name] = true;

					continue;
				}
				$relations[$name] = $this->bindVisibleRelation($child, $record, $value);

				continue;
			}

			$this->mergeBoundPromotions(
				$fieldBindings,
				$computed,
				$relations,
				$deferred,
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
		if ($deferred !== []) {
			$entry['deferred'] = $deferred;
		}

		$ctx = $branchContext;
		$existing = $startingRecord->context($ctx);
		if ($existing !== null && ($forceOwnContext || $computes || $existing !== $entry)) {
			$ctx = new stdClass();
		}
		$startingRecord->setContext($ctx, $entry);
		if ($ctx === $branchContext && ! $forceOwnContext && ! $computes && $occurrence === null && $branch instanceof Load) {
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
	 * @return array{members: list<Record>, singular: bool, coverage: RelationLoadKnowledge, context: object, contexts?: list<object>, schema: RepresentationSchema}
	 */
	private function bindVisibleRelation(Load $branch, Record $owner, Record|array|null $value, ?bool $forceMany = null): array
	{
		$isMany = $forceMany ?? $branch->returnsMany();
		$defaultCtx = $branch->readContext();
		$members = [];
		$contexts = [];
		$hasCustomContext = false;

		if (is_array($value) && array_is_list($value)) {
			foreach ($value as $item) {
				[$childStart, $childCtx] = $this->bindVisibleItem($branch, $item);
				$members[] = $childStart;
				$contexts[] = $childCtx;
				if ($childCtx !== $defaultCtx) {
					$hasCustomContext = true;
				}
			}
		} elseif ($value !== null) {
			[$childStart, $childCtx] = $this->bindVisibleItem($branch, $value);
			$members[] = $childStart;
			$contexts[] = $childCtx;
			if ($childCtx !== $defaultCtx) {
				$hasCustomContext = true;
			}
		}

		$entry = [
			'members' => $members,
			'singular' => ! $isMany,
			'coverage' => $branch->coverage($owner),
			'context' => $defaultCtx,
			'schema' => $branch->getRepresentationSchema(),
		];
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
		$shared = $share ? ($this->sharedSources[spl_object_id($branch)][spl_object_id($record)] ?? null) : null;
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
					if (! $branch->readValue($record, $name, $input)) {
						throw LoadRuntimeException::missingRecordField($name);
					}
					$inputs[$name] = $input;
				}
				$computed[$path] = $node->evaluate($inputs);

				continue;
			}

			if ($node instanceof FieldNode) {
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
					if (! $managed && $visible) {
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
					$this->sharedSources[spl_object_id($branch)][spl_object_id($record)] = $resolved;
				}
				$sources = $links === [] ? $resolved : $links + $resolved;
			}
			$fieldBindings = $projectScalars ? FetchedRow::observedBindings($branch->read, $schema, $sources) : [];
		}

		/** @var array<int|string, Record> $sources */
		return [$fieldBindings, $sources, $computed];
	}

	/**
	 * @param array<string, array{int|string, string}> $fieldBindings
	 * @param array<string, mixed> $computed
	 * @param array<string, array<string, mixed>> $relations
	 * @param array<string, true> $deferred
	 * @param HiddenPromotions $promotions
	 */
	private function mergeBoundPromotions(
		array $fieldBindings,
		array &$computed,
		array &$relations,
		array &$deferred,
		array $promotions,
		string $parentPath,
	): void {
		foreach ($promotions as $name => $entry) {
			if (isset($fieldBindings[$name]) || array_key_exists($name, $computed) || isset($relations[$name])) {
				throw RelationSelectionException::ambiguousPromotion($parentPath, $name);
			}

			$items = $entry['items'];
			$value = $entry['collection'] ? array_values($items) : ($items === [] ? null : reset($items));
			$targetBranch = $entry['branch'];
			if ($targetBranch->selection->getRelationPath()->destination === null) {
				$computed[$name] = $this->extractDeferredProjection($targetBranch, $value);
				$deferred[$name] = true;

				continue;
			}

			$defaultCtx = $targetBranch->readContext();
			$members = [];
			$contexts = [];
			$hasCustomContext = false;
			if (is_array($value) && array_is_list($value)) {
				foreach ($value as $item) {
					[$childStart, $childCtx] = $this->bindVisibleItem($targetBranch, $item);
					$members[] = $childStart;
					$contexts[] = $childCtx;
					if ($childCtx !== $defaultCtx) {
						$hasCustomContext = true;
					}
				}
			} elseif ($value !== null) {
				[$childStart, $childCtx] = $this->bindVisibleItem($targetBranch, $value);
				$members[] = $childStart;
				$contexts[] = $childCtx;
				if ($childCtx !== $defaultCtx) {
					$hasCustomContext = true;
				}
			}

			$relEntry = [
				'members' => $members,
				'singular' => ! $entry['collection'],
				'context' => $defaultCtx,
				'schema' => $targetBranch->getRepresentationSchema(),
			];
			if ($hasCustomContext) {
				$relEntry['contexts'] = $contexts;
			}
			$relations[$name] = $relEntry;
		}
	}

	// ---- External (non-store) FetchedRow projection path ----

	/**
	 * @param ChildValue $value
	 * @return array{mixed, FetchedRow|list<FetchedRow>|null}
	 */
	private function buildExternalVisibleOutput(
		Load $branch,
		Record|array|null $value,
	): array {
		if (is_array($value) && array_is_list($value)) {
			$public = $fetched = [];
			foreach ($value as $record) {
				$row = $this->buildExternalVisibleRecord($branch, $record);
				$public[] = $row['public'];
				$fetched[] = $row['fetched'];
			}

			return [$public, $fetched];
		}

		if ($value === null) {
			return [null, null];
		}

		$row = $this->buildExternalVisibleRecord($branch, $value);

		return [$row['public'], $row['fetched']];
	}

	/**
	 * @return array{public: array<string, mixed>, fetched: ?FetchedRow}
	 */
	private function buildExternalVisibleRecord(
		Load $branch,
		Record|array $item,
	): array {
		$record = is_array($item) ? $item['target'] : $item;
		if (($projection = $record->context($branch->context())['projection'] ?? null) !== null) {
			return ['public' => $projection, 'fetched' => null];
		}

		return $this->projectExternalLevelRecord(
			$branch,
			$record,
			projectScalars: $branch->selection->isSelected(),
			promotionParent: $this->promotionPath($branch),
			occurrence: is_array($item) ? $item : null,
		);
	}

	/**
	 * @return array{public: array<string, mixed>, fetched: FetchedRow}
	 */
	private function projectExternalLevelRecord(
		LoadBranch $branch,
		Record $record,
		bool $projectScalars,
		string $promotionParent,
		?array $occurrence = null,
	): array {
		[$public, $values, $computed] = $this->projectExternalScalars($branch, $record, $projectScalars, $occurrence);
		$relations = [];

		foreach ($branch->getChildren() as $level) {
			$child = $level->result;
			$name = $child->selection->getName();
			if ($child->selection->isVisible()) {
				[$public[$name], $childRow] = $this->buildExternalVisibleOutput($child, $child->members($record));
				$relations[$name] = $childRow;

				continue;
			}

			$this->mergeExternalPromotions(
				$public,
				$relations,
				$this->collectHiddenOutput($child, $child->members($record)),
				$promotionParent,
			);
		}

		return ['public' => $public, 'fetched' => new FetchedRow(
			$values,
			$relations,
			coverage: $branch->relationCoverage($record),
			computed: $computed,
			fieldBindings: $branch->managed ? FetchedRow::observedBindings($branch->read, $branch->getRepresentationSchema(), $values) : null,
		)];
	}

	/**
	 * @return array{array<string, mixed>, array<int|string, Record|array<string, mixed>>, array<string, mixed>}
	 */
	private function projectExternalScalars(
		LoadBranch $branch,
		Record $record,
		bool $projectScalars,
		?array $occurrence,
	): array {
		$links = $occurrence['sources'] ?? [];
		if (! $branch->managed) {
			foreach ($links as $key => $link) {
				$links[$key] = $branch->fields($link);
			}
		}
		$share = $branch instanceof Load;
		$shared = $share ? ($this->sharedSources[spl_object_id($branch)][spl_object_id($record)] ?? null) : null;
		$sources = $shared === null ? $links : $links + $shared;
		$public = [];
		$values = $computed = [];
		$schema = $branch->getRepresentationSchema();
		$groups = $schema->getGroupedPaths();
		if ($branch->managed && $shared === null) {
			$values[$schema->getRepresentedSourceKey()] = $record;
		}
		foreach ($schema->getBindings() as $path => $node) {
			if ($node instanceof AbstractRelationNode) {
				continue;
			}
			$visible = $projectScalars && ! ($node instanceof FieldNode && $node->isImplicit());
			$capture = $shared === null && $node instanceof FieldNode && ! isset($links[$node->getSourcePathKey()]);
			if (! $visible && ! $capture) {
				continue;
			}

			if ($occurrence !== null && array_key_exists($path, $occurrence['expressions'])) {
				$value = $occurrence['expressions'][$path];
			} elseif ($node instanceof ObjectNode) {
				$value = [];
			} elseif ($node instanceof ComputedNode) {
				$inputs = [];
				foreach ($node->inputs() as $name) {
					if (! $branch->readValue($record, $name, $input)) {
						throw LoadRuntimeException::missingRecordField($name);
					}
					$inputs[$name] = $input;
				}
				$value = $node->evaluate($inputs);
			} elseif (! $branch->getFetchMapping()->readValue($branch, $record, $sources, $node, $value)) {
				continue;
			}

			if ($branch->managed && ! $node instanceof FieldNode && ! $node instanceof ObjectNode) {
				$computed[$path] = $value;
			}
			if ($capture && ! (($values[$node->getSourcePathKey()] ?? null) instanceof Record)) {
				FetchedRow::capture($values, $node, $value);
			}
			if (! $visible) {
				continue;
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

		if ($shared === null) {
			if ($branch->managed) {
				$values = array_diff_key(FetchedRow::resolveSources($branch->read, $schema, $links + $values), $links);
			}
			if ($share) {
				$this->sharedSources[spl_object_id($branch)][spl_object_id($record)] = $values;
			}
			$sources = $links === [] ? $values : $links + $values;
		}

		return [$public, $sources, $computed];
	}

	/**
	 * @param array<string, mixed> $public
	 * @param array<string, mixed> $relations
	 * @param HiddenPromotions $promotions
	 */
	private function mergeExternalPromotions(
		array &$public,
		array &$relations,
		array $promotions,
		string $parentPath,
	): void {
		foreach ($promotions as $name => $entry) {
			if (array_key_exists($name, $public)) {
				throw RelationSelectionException::ambiguousPromotion($parentPath, $name);
			}

			$items = $entry['items'];
			$value = $entry['collection'] ? array_values($items) : ($items === [] ? null : reset($items));
			[$public[$name], $childRow] = $this->buildExternalVisibleOutput($entry['branch'], $value);
			$relations[$name] = $childRow;
		}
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
