<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Result\FetchedRow;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\RelationNode;

/**
 * @phpstan-type ProjectedRow array{public: array<string, mixed>, fetched: ?FetchedRow}
 * @phpstan-type HiddenPromotionItem array{identity: int, value: mixed, fetched: mixed}
 * @phpstan-type HiddenPromotion array{branch: RelationLoadBranch, collection: bool, value: mixed, fetched: mixed, items: array<int, HiddenPromotionItem>}
 * @phpstan-type HiddenPromotions array<string, HiddenPromotion>
 */
final readonly class RelationOutputProcessor
{
	public function __construct(private bool $includeSources)
	{
	}

	/**
	 * Flat joins retain every raw row. With relation attachments the loaders
	 * have already folded the rows into ordered root records.
	 * @param list<array<string, mixed>>|null $rawRows
	 * @return array{list<array<string, mixed>>, list<FetchedRow>|null}
	 */
	public function processRoot(RootLoadBranch $root, ?array $rawRows = null): array
	{
		$public = [];
		$fetched = $this->includeSources ? [] : null;
		foreach ($rawRows ?? $root->getRecords() as $item) {
			$record = is_array($item) ? new ResultRecord($root->extractRow($item)) : $item;
			$row = $this->projectLevelRecord($root, $record, projectScalars: true, promotionParent: 'root');
			$public[] = $row['public'];
			if ($fetched !== null) {
				$fetched[] = $row['fetched'];
			}
		}

		return [$public, $fetched];
	}

	/**
	 * @param ResultRecord|list<ResultRecord|ResultOccurrence>|null $value
	 * @return array{mixed, FetchedRow|list<FetchedRow>|null}
	 */
	private function buildVisibleOutput(
		RelationLoadBranch $branch,
		ResultRecord|array|null $value,
	): array {
		if ($branch->returnsMany()) {
			$public = $fetched = [];
			foreach (is_array($value) ? $value : [] as $record) {
				$row = $this->buildVisibleRecord($branch, $record);
				$public[] = $row['public'];
				if ($this->includeSources) {
					$fetched[] = $row['fetched'];
				}
			}

			return [$public, $this->includeSources ? $fetched : null];
		}

		if (! $value instanceof ResultRecord) {
			return [null, null];
		}

		$row = $this->buildVisibleRecord($branch, $value);

		return [$row['public'], $row['fetched']];
	}

	/**
	 * @param ResultRecord|list<ResultRecord|ResultOccurrence>|null $value
	 * @return HiddenPromotions
	 */
	private function collectHiddenOutput(
		RelationLoadBranch $branch,
		ResultRecord|array|null $value,
	): array {
		if ($branch->returnsMany()) {
			$promoted = $this->defaultHiddenPromotions($branch, true);

			foreach (is_array($value) ? $value : [] as $record) {
				$this->mergeHiddenCollectionPromotions(
					$promoted,
					$this->collectHiddenRecordOutput($branch, $record instanceof ResultOccurrence ? $record->target : $record),
				);
			}

			return $promoted;
		}

		if (! $value instanceof ResultRecord) {
			return $this->defaultHiddenPromotions($branch);
		}

		return $this->collectHiddenRecordOutput($branch, $value);
	}

	/**
	 * @return ProjectedRow
	 */
	private function buildVisibleRecord(
		RelationLoadBranch $branch,
		ResultRecord|ResultOccurrence $item,
	): array {
		$record = $item instanceof ResultOccurrence ? $item->target : $item;
		if ($record->projection !== null) {
			return ['public' => $record->projection, 'fetched' => null];
		}

		return $this->projectLevelRecord(
			$branch,
			$record,
			projectScalars: $branch->getRelationRef()->isSelected(),
			promotionParent: $this->promotionPath($branch),
			sources: $item instanceof ResultOccurrence ? $item->sources : [],
		);
	}

	/**
	 * @return ProjectedRow
	 */
	private function projectLevelRecord(
		LoadBranch $branch,
		ResultRecord $record,
		bool $projectScalars,
		string $promotionParent,
		array $sources = [],
	): array {
		$public = [];
		$relations = [];
		$values = [];
		if ($projectScalars || $this->includeSources) {
			[$public, $values] = $this->projectScalars($branch, $record, $projectScalars, $sources);
		}

		foreach ($branch->getChildren() as $child) {
			$name = $child->getRelationRef()->getName();
			$value = $record->children[$name] ?? ($child->returnsMany() ? [] : null);

			if ($child->getRelationRef()->isVisible()) {
				[$public[$name], $childRow] = $this->buildVisibleOutput($child, $value);
				if ($this->includeSources) {
					$relations[$name] = $childRow;
				}

				continue;
			}

			$this->mergePromotions(
				$public,
				$relations,
				$this->collectHiddenOutput($child, $value),
				$promotionParent,
			);
		}

		return ['public' => $public, 'fetched' => $this->includeSources ? new FetchedRow($values, $relations) : null];
	}

	/**
	 * Resolve each binding once, before grouping, aliasing or mapping its public value.
	 * @return array{array<string, mixed>, array<int|string, array<string, mixed>>}
	 */
	private function projectScalars(
		LoadBranch $branch,
		ResultRecord $record,
		bool $projectScalars,
		array $sources,
	): array {
		$public = $values = [];
		$schema = $branch->getRepresentationSchema();
		$groups = $schema->getGroupedPaths();
		foreach ($schema->getBindings() as $path => $node) {
			if ($node instanceof RelationNode) {
				continue;
			}
			$visible = $projectScalars && ! ($node instanceof FieldNode && $node->isImplicit());
			$capture = $this->includeSources && $node instanceof FieldNode;
			if (! $visible && ! $capture) {
				continue;
			}

			if ($node instanceof ObjectNode) {
				$value = [];
			} elseif ($node instanceof ComputedNode) {
				$inputs = [];
				foreach ($node->inputs() as $name) {
					$inputs[$name] = $record->values[$name];
				}
				$value = $node->evaluate($inputs);
			} elseif (! $branch->getFetchMapping()->readValue($branch, $record, $sources, $node, $value)) {
				continue;
			}

			if ($capture) {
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

		return [$public, $values];
	}

	/**
	 * @return HiddenPromotions
	 */
	private function collectHiddenRecordOutput(
		RelationLoadBranch $branch,
		ResultRecord $record,
	): array {
		$promoted = [];

		foreach ($branch->getChildren() as $child) {
			$name = $child->getRelationRef()->getName();
			$value = $record->children[$name] ?? ($child->returnsMany() ? [] : null);

			if ($child->getRelationRef()->isVisible()) {
				$items = $this->projectPromotionItems($child, $value);
				$first = $items !== [] ? reset($items) : null;
				$promoted[$name] = [
					'branch' => $child,
					'collection' => $child->returnsMany(),
					'value' => $child->returnsMany()
						? array_column($items, 'value')
						: ($first['value'] ?? null),
					'fetched' => $this->includeSources
						? ($child->returnsMany()
							? array_column($items, 'fetched')
							: ($first['fetched'] ?? null))
						: null,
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
					'fetched' => $collection ? [] : null,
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
	): array {
		if ($branch->returnsMany()) {
			$items = [];

			foreach (is_array($value) ? $value : [] as $record) {
				$identity = spl_object_id($record);

				if (isset($items[$identity])) {
					continue;
				}

				$projected = $this->buildVisibleRecord($branch, $record);
				$items[$identity] = [
					'identity' => $identity,
					'value' => $projected['public'],
					'fetched' => $projected['fetched'],
				];
			}

			return $items;
		}

		if (! $value instanceof ResultRecord) {
			return [];
		}

		$identity = spl_object_id($value);
		$projected = $this->buildVisibleRecord($branch, $value);

		return [
			$identity => [
				'identity' => $identity,
				'value' => $projected['public'],
				'fetched' => $projected['fetched'],
			],
		];
	}

	/**
	 * @param array<string, mixed> $public
	 * @param array<string, mixed> $relations
	 * @param HiddenPromotions $promotions
	 */
	private function mergePromotions(
		array &$public,
		array &$relations,
		array $promotions,
		string $parentPath,
	): void {
		foreach ($promotions as $name => $entry) {
			if (array_key_exists($name, $public)) {
				throw RelationSelectionException::ambiguousPromotion($parentPath, $name);
			}

			$public[$name] = $entry['value'];
			if ($this->includeSources) {
				$relations[$name] = $entry['fetched'];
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
	): void {
		foreach ($incoming as $name => $entry) {
			$branch = $entry['branch'];

			if (! isset($target[$name])) {
				$target[$name] = [
					'branch' => $branch,
					'collection' => true,
					'value' => [],
					'fetched' => [],
					'items' => [],
				];
			} elseif ($target[$name]['branch'] !== $branch) {
				throw RelationSelectionException::ambiguousPromotion($this->promotionPath($branch), $name);
			}

			foreach ($entry['items'] as $recordId => $item) {
				if (! isset($target[$name]['items'][$recordId])) {
					$target[$name]['items'][$recordId] = $item;
					$target[$name]['value'][] = $item['value'];
					if ($this->includeSources) {
						$target[$name]['fetched'][] = $item['fetched'];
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
