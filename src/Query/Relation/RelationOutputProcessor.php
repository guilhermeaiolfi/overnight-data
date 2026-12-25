<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\RepresentationFieldSchema;

/**
 * @phpstan-type ProjectedRow array{public: array<string, mixed>, identity: array<string, mixed>}
 * @phpstan-type HiddenPromotionItem array{identity: int, value: mixed, overlay: mixed}
 * @phpstan-type HiddenPromotion array{branch: RelationLoadBranch, collection: bool, value: mixed, overlay: mixed, items: array<int, HiddenPromotionItem>}
 * @phpstan-type HiddenPromotions array<string, HiddenPromotion>
 */
final class RelationOutputProcessor
{
	/**
	 * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>|null}
	 */
	public function processRoot(RootLoadBranch $root, bool $includeIdentity = true): array
	{
		$publicPaths = $this->publicScalarPathsFor($root);
		$projected = [];

		foreach ($root->getRecords() as $record) {
			$projected[] = $this->projectLevelRecord(
				$root,
				$record,
				$publicPaths,
				projectScalars: true,
				promotionParent: 'root',
				includeIdentity: $includeIdentity,
			);
		}

		return $this->splitProjectedList($projected, $includeIdentity);
	}

	/**
	 * Remap SQL aliases to output names one row at a time (no identity fold).
	 * Used when there are no relation attaches — including flat JOIN selects
	 * that must keep multiplied rows.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>|null}
	 */
	public function processRawRows(
		RootLoadBranch $root,
		array $rows,
		bool $includeIdentity = true,
	): array {
		$publicPaths = $this->publicScalarPathsFor($root);
		$projected = [];

		foreach ($rows as $row) {
			$projected[] = $this->projectLevelRecord(
				$root,
				new ResultRecord($root->extractRow($row, includeMissingAsNull: false)),
				$publicPaths,
				projectScalars: true,
				promotionParent: 'root',
				includeIdentity: $includeIdentity,
			);
		}

		return $this->splitProjectedList($projected, $includeIdentity);
	}

	/**
	 * @param list<ProjectedRow> $projected
	 * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>|null}
	 */
	private function splitProjectedList(array $projected, bool $includeIdentity): array
	{
		$public = [];
		$identity = $includeIdentity ? [] : null;

		foreach ($projected as $row) {
			$public[] = $row['public'];
			if ($identity !== null) {
				$identity[] = $row['identity'];
			}
		}

		return [$public, $identity];
	}

	/**
	 * @param ResultRecord|list<ResultRecord|ResultOccurrence>|null $value
	 * @return list<ProjectedRow>|ProjectedRow|null
	 */
	private function buildVisibleOutput(
		RelationLoadBranch $branch,
		ResultRecord|array|null $value,
		bool $includeIdentity,
	): array|null {
		if ($branch->returnsMany()) {
			$projected = [];

			foreach (is_array($value) ? $value : [] as $record) {
				$projected[] = $this->buildVisibleRecord($branch, $record, $includeIdentity);
			}

			return $projected;
		}

		if (! $value instanceof ResultRecord) {
			return null;
		}

		return $this->buildVisibleRecord($branch, $value, $includeIdentity);
	}

	/**
	 * @param list<ProjectedRow>|ProjectedRow|null $projected
	 * @return array{0: mixed, 1: mixed}
	 */
	private function splitVisibleOutput(array|null $projected, bool $many, bool $includeIdentity): array
	{
		if ($many) {
			$public = [];
			$identity = [];

			foreach (is_array($projected) ? $projected : [] as $row) {
				$public[] = $row['public'];
				if ($includeIdentity) {
					$identity[] = $row['identity'];
				}
			}

			return [$public, $includeIdentity ? $identity : null];
		}

		if ($projected === null) {
			return [null, null];
		}

		/** @var ProjectedRow $projected */
		return [$projected['public'], $includeIdentity ? $projected['identity'] : null];
	}

	/**
	 * @param ResultRecord|list<ResultRecord|ResultOccurrence>|null $value
	 * @return HiddenPromotions
	 */
	private function collectHiddenOutput(
		RelationLoadBranch $branch,
		ResultRecord|array|null $value,
		bool $includeIdentity,
	): array {
		if ($branch->returnsMany()) {
			$promoted = $this->defaultHiddenPromotions($branch, true);

			foreach (is_array($value) ? $value : [] as $record) {
				$this->mergeHiddenCollectionPromotions(
					$promoted,
					$this->collectHiddenRecordOutput($branch, $record instanceof ResultOccurrence ? $record->target : $record, $includeIdentity),
					$includeIdentity,
				);
			}

			return $promoted;
		}

		if (! $value instanceof ResultRecord) {
			return $this->defaultHiddenPromotions($branch);
		}

		return $this->collectHiddenRecordOutput($branch, $value, $includeIdentity);
	}

	/**
	 * @return ProjectedRow
	 */
	private function buildVisibleRecord(
		RelationLoadBranch $branch,
		ResultRecord|ResultOccurrence $item,
		bool $includeIdentity,
	): array {
		$record = $item instanceof ResultOccurrence ? $item->target : $item;
		if ($record->projection !== null) {
			return ['public' => $record->projection, 'identity' => []];
		}

		return $this->projectLevelRecord(
			$branch,
			$record,
			$this->publicScalarPathsFor($branch),
			projectScalars: $branch->getRelationRef()->isSelected(),
			promotionParent: $this->promotionPath($branch),
			includeIdentity: $includeIdentity,
			sources: $item instanceof ResultOccurrence ? $item->sources : [],
		);
	}

	/**
	 * @param list<string> $publicPaths
	 * @return ProjectedRow
	 */
	private function projectLevelRecord(
		LoadBranch $branch,
		ResultRecord $record,
		array $publicPaths,
		bool $projectScalars,
		string $promotionParent,
		bool $includeIdentity,
		array $sources = [],
	): array {
		$public = [];
		$identity = [];

		if ($projectScalars) {
			[$public, $identity] = $this->projectScalars($branch, $record, $publicPaths, $includeIdentity, $sources);
		}

		foreach ($branch->getChildren() as $child) {
			$name = $child->getRelationRef()->getName();
			$value = $record->children[$name] ?? ($child->returnsMany() ? [] : null);

			if ($child->getRelationRef()->isVisible()) {
				[$childPublic, $childIdentity] = $this->splitVisibleOutput(
					$this->buildVisibleOutput($child, $value, $includeIdentity),
					$child->returnsMany(),
					$includeIdentity,
				);
				$public[$name] = $childPublic;
				if ($includeIdentity) {
					$identity[$name] = $childIdentity;
				}

				continue;
			}

			$this->mergePromotions(
				$public,
				$identity,
				$this->collectHiddenOutput($child, $value, $includeIdentity),
				$promotionParent,
				$includeIdentity,
			);
		}

		return ['public' => $public, 'identity' => $identity];
	}

	/**
	 * @param list<string> $publicPaths
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
	 */
	private function projectScalars(
		LoadBranch $branch,
		ResultRecord $record,
		array $publicPaths,
		bool $includeIdentity,
		array $sources,
	): array {
		$public = [];
		$identity = [];

		$schema = $branch->getRepresentationSchema();
		foreach ($publicPaths as $path) {
			$node = $schema->getNodes()[$path];
			if ($node instanceof ObjectNode) {
				$public[$path] = $this->projectObject($node, $path, $branch, $record, $sources);
			} else {
				$this->assignPathValue($public, $branch, $record, $path, $sources);
			}
		}

		if (! $includeIdentity) {
			return [$public, $identity];
		}

		foreach ($this->implicitScalarPathsFor($branch) as $path) {
			$this->assignPathValue($identity, $branch, $record, $path, $sources);
		}

		foreach ($branch->getRepresentationSchema()->getSources() as $source) {
			foreach ($source->getPrimaryKeyPaths() as $path) {
				if ($path === null || array_key_exists($path, $identity)) {
					continue;
				}

				if (array_key_exists($path, $public)) {
					$identity[$path] = $public[$path];
				} elseif ($schema->hasField($path)) {
					$this->assignPathValue($identity, $branch, $record, $path, $sources);
				}
			}
		}

		return [$public, $identity];
	}

	private function projectObject(ObjectNode $node, string $prefix, LoadBranch $branch, ResultRecord $record, array $sources): array
	{
		$item = [];
		foreach ($node->children as $name => $child) {
			$path = $prefix . '.' . $name;
			if ($child instanceof ObjectNode) {
				$item[$name] = $this->projectObject($child, $path, $branch, $record, $sources);
			} else {
				$this->assignPathValue($item, $branch, $record, $path, $sources, $name);
			}
		}

		return $item;
	}

	/** @param array<string, mixed> $item */
	private function assignPathValue(array &$item, LoadBranch $branch, ResultRecord $record, string $path, array $sources, ?string $key = null): void
	{
		$key ??= $path;
		$node = $branch->getRepresentationSchema()->getLeaves()[$path] ?? null;
		if ($sources !== [] && $node instanceof RepresentationFieldSchema && isset($sources[$node->getSourcePathKey()])) {
			$item[$key] = $sources[$node->getSourcePathKey()][$node->getFieldName()];

			return;
		}
		if ($node instanceof ComputedNode) {
			$inputs = [];
			foreach ($node->inputs() as $name) {
				$inputs[$name] = $record->values[$name];
			}
			$item[$key] = $node->evaluate($inputs);

			return;
		}

		$binding = $branch->getFetchMapping()->resolvePath($branch, $path);

		if ($binding === null) {
			if (! $branch->hasQuery() && array_key_exists($path, $record->values)) {
				$item[$key] = $record->values[$path];
			}

			return;
		}

		$valueKey = $binding['valueKey'];
		$childPath = $binding['childPath'];

		if ($childPath !== null) {
			$fromChild = $this->scalarFromChildPath($branch, $record, $childPath, $valueKey);

			if ($fromChild['found']) {
				$item[$key] = $fromChild['value'];
			}

			return;
		}

		if (array_key_exists($valueKey, $record->values)) {
			$item[$key] = $record->values[$valueKey];
		}
	}

	/**
	 * @param list<string> $relativePath
	 * @return array{found: bool, value: mixed}
	 */
	private function scalarFromChildPath(
		LoadBranch $branch,
		ResultRecord $record,
		array $relativePath,
		string $valueKey,
	): array {
		$currentRecord = $record;
		$currentBranch = $branch;

		foreach ($relativePath as $segment) {
			$child = $this->childBranchNamed($currentBranch, $segment);

			if (! $child instanceof RelationLoadBranch || $child->returnsMany()) {
				return ['found' => false, 'value' => null];
			}

			$next = $currentRecord->children[$segment] ?? null;

			if ($next === null) {
				return ['found' => true, 'value' => null];
			}

			if (! $next instanceof ResultRecord) {
				return ['found' => false, 'value' => null];
			}

			$currentRecord = $next;
			$currentBranch = $child;
		}

		if (array_key_exists($valueKey, $currentRecord->values)) {
			return ['found' => true, 'value' => $currentRecord->values[$valueKey]];
		}

		return ['found' => false, 'value' => null];
	}

	private function childBranchNamed(LoadBranch $parent, string $name): ?RelationLoadBranch
	{
		foreach ($parent->getChildren() as $child) {
			if ($child->getRelationRef()->getName() === $name) {
				return $child;
			}
		}

		return null;
	}

	/**
	 * @return list<string>
	 */
	private function publicScalarPathsFor(LoadBranch $branch): array
	{
		return $branch->getRepresentationSchema()->getPublicScalarPaths();
	}

	/**
	 * @return list<string>
	 */
	private function implicitScalarPathsFor(LoadBranch $branch): array
	{
		return $branch->getRepresentationSchema()->getImplicitScalarPaths();
	}

	/**
	 * @return HiddenPromotions
	 */
	private function collectHiddenRecordOutput(
		RelationLoadBranch $branch,
		ResultRecord $record,
		bool $includeIdentity,
	): array {
		$promoted = [];

		foreach ($branch->getChildren() as $child) {
			$name = $child->getRelationRef()->getName();
			$value = $record->children[$name] ?? ($child->returnsMany() ? [] : null);

			if ($child->getRelationRef()->isVisible()) {
				$items = $this->projectPromotionItems($child, $value, $includeIdentity);
				$first = $items !== [] ? reset($items) : null;
				$promoted[$name] = [
					'branch' => $child,
					'collection' => $child->returnsMany(),
					'value' => $child->returnsMany()
						? array_column($items, 'value')
						: ($first['value'] ?? null),
					'overlay' => $includeIdentity
						? ($child->returnsMany()
							? array_column($items, 'overlay')
							: ($first['overlay'] ?? null))
						: null,
					'items' => $items,
				];

				continue;
			}

			$this->mergeHiddenNameMaps(
				$promoted,
				$this->collectHiddenOutput($child, $value, $includeIdentity),
				$this->promotionPath($branch),
			);
		}

		return $promoted;
	}

	/**
	 * @return HiddenPromotions
	 */
	private function defaultHiddenPromotions(RelationLoadBranch $branch, bool $forceCollection = false): array
	{
		$promoted = [];

		foreach ($branch->getChildren() as $child) {
			$name = $child->getRelationRef()->getName();

			if ($child->getRelationRef()->isVisible()) {
				$collection = $forceCollection || $child->returnsMany();
				$promoted[$name] = [
					'branch' => $child,
					'collection' => $collection,
					'value' => $collection ? [] : null,
					'overlay' => $collection ? [] : null,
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
	 * @param ResultRecord|list<ResultRecord|ResultOccurrence>|null $value
	 * @return array<int, HiddenPromotionItem>
	 */
	private function projectPromotionItems(
		RelationLoadBranch $branch,
		ResultRecord|array|null $value,
		bool $includeIdentity,
	): array {
		if ($branch->returnsMany()) {
			$items = [];

			foreach (is_array($value) ? $value : [] as $record) {
				$identity = spl_object_id($record);

				if (isset($items[$identity])) {
					continue;
				}

				$projected = $this->buildVisibleRecord($branch, $record, $includeIdentity);
				$items[$identity] = [
					'identity' => $identity,
					'value' => $projected['public'],
					'overlay' => $projected['identity'],
				];
			}

			return $items;
		}

		if (! $value instanceof ResultRecord) {
			return [];
		}

		$identity = spl_object_id($value);
		$projected = $this->buildVisibleRecord($branch, $value, $includeIdentity);

		return [
			$identity => [
				'identity' => $identity,
				'value' => $projected['public'],
				'overlay' => $projected['identity'],
			],
		];
	}

	/**
	 * @param array<string, mixed> $public
	 * @param array<string, mixed> $identity
	 * @param HiddenPromotions $promotions
	 */
	private function mergePromotions(
		array &$public,
		array &$identity,
		array $promotions,
		string $parentPath,
		bool $includeIdentity,
	): void {
		foreach ($promotions as $name => $entry) {
			if (array_key_exists($name, $public) || ($includeIdentity && array_key_exists($name, $identity))) {
				throw RelationSelectionException::ambiguousPromotion($parentPath, $name);
			}

			$public[$name] = $entry['value'];
			if ($includeIdentity) {
				$identity[$name] = $entry['overlay'];
			}
		}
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
		bool $includeIdentity,
	): void {
		foreach ($incoming as $name => $entry) {
			$branch = $entry['branch'];

			if (! isset($target[$name])) {
				$target[$name] = [
					'branch' => $branch,
					'collection' => true,
					'value' => [],
					'overlay' => [],
					'items' => [],
				];
			} elseif ($target[$name]['branch'] !== $branch) {
				throw RelationSelectionException::ambiguousPromotion($this->promotionPath($branch), $name);
			}

			foreach ($entry['items'] as $recordId => $item) {
				if (! isset($target[$name]['items'][$recordId])) {
					$target[$name]['items'][$recordId] = $item;
					$target[$name]['value'][] = $item['value'];
					if ($includeIdentity) {
						$target[$name]['overlay'][] = $item['overlay'];
					}
				}
			}
		}
	}

	private function promotionPath(RelationLoadBranch $branch): string
	{
		return implode('.', $branch->getRelationRef()->getPath());
	}
}
