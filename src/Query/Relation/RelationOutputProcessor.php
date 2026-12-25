<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Result\FetchedRow;
use ON\Data\Schema\AbstractRelationNode;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectNode;

/**
 * @phpstan-type ProjectedRow array{public: array<string, mixed>, fetched: ?FetchedRow}
 * @phpstan-import-type ChildValue from ResultRecord
 * @phpstan-type HiddenPromotion array{branch: Load, collection: bool, items: array<int|string, ResultRecord|ResultOccurrence>}
 * @phpstan-type HiddenPromotions array<string, HiddenPromotion>
 */
final class RelationOutputProcessor
{
	/** @var array<int, array<int, array>> Branch and target => selected logical source values. */
	private array $sharedSources = [];

	/** @var array<int, array{ResultRecord, mixed}|false> Last read-only leaf per selection. */
	private array $lastLeaf = [];

	private bool $includeSources;

	/**
	 * Flat joins retain every raw row. With relation attachments the loaders
	 * have already folded the rows into ordered root records.
	 * @param list<array<string, mixed>>|null $rawRows
	 * @param list<FetchedRow>|null $fetched
	 * @return iterable<int, array<string, mixed>>
	 */
	public function processRoot(RootLoadBranch $root, ?array $rawRows, ?array &$fetched): iterable
	{
		$this->includeSources = $fetched !== null;

		try {
			foreach ($rawRows ?? $root->getRecords() as $item) {
				$record = is_array($item) ? new ResultRecord($root->extractRow($item)) : $item;
				$row = $this->projectLevelRecord($root, $record, projectScalars: true, promotionParent: 'root');
				if ($fetched !== null) {
					$fetched[] = $row['fetched'];
				}

				yield $row['public'];
			}
		} finally {
			$this->sharedSources = $this->lastLeaf = [];
		}
	}

	/**
	 * @param ChildValue $value
	 * @return array{mixed, FetchedRow|list<FetchedRow>|null}
	 */
	private function buildVisibleOutput(
		Load $branch,
		ResultRecord|ResultOccurrence|array|null $value,
	): array {
		if (is_array($value)) {
			$public = $fetched = [];
			foreach ($value as $record) {
				$row = $this->buildVisibleRecord($branch, $record);
				$public[] = $row['public'];
				if ($this->includeSources) {
					$fetched[] = $row['fetched'];
				}
			}

			return [$public, $this->includeSources ? $fetched : null];
		}

		if ($value === null) {
			return [null, null];
		}

		$row = $this->buildVisibleRecord($branch, $value);

		return [$row['public'], $row['fetched']];
	}

	/**
	 * @param ChildValue $value
	 * @return HiddenPromotions
	 */
	private function collectHiddenOutput(
		Load $branch,
		ResultRecord|ResultOccurrence|array|null $value,
	): array {
		if (is_array($value)) {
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
	 * @return ProjectedRow
	 */
	private function buildVisibleRecord(
		Load $branch,
		ResultRecord|ResultOccurrence $item,
	): array {
		$record = $item instanceof ResultOccurrence ? $item->target : $item;
		if ($record->projection !== null) {
			return ['public' => $record->projection, 'fetched' => null];
		}

		return $this->projectLevelRecord(
			$branch,
			$record,
			projectScalars: $branch->selection->isSelected(),
			promotionParent: $this->promotionPath($branch),
			occurrence: $item instanceof ResultOccurrence ? $item : null,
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
		?ResultOccurrence $occurrence = null,
	): array {
		$public = [];
		$relations = [];
		$values = [];
		if ($projectScalars || $this->includeSources) {
			[$public, $values] = $this->projectScalars($branch, $record, $projectScalars, $occurrence);
		}

		foreach ($branch->getChildren() as $level) {
			$child = $level->result;
			$name = $child->selection->getName();
			if ($child->selection->isVisible()) {
				if (! $this->includeSources && $occurrence !== null && $child->getChildren() === []
					&& $child->selection->getRelationPath()->destination !== null) {
					$public[$name] = $this->projectLeaf($child, $record);

					continue;
				}
				[$public[$name], $childRow] = $this->buildVisibleOutput($child, $child->members($record));
				if ($this->includeSources) {
					$relations[$name] = $childRow;
				}

				continue;
			}

			$this->mergePromotions(
				$public,
				$relations,
				$this->collectHiddenOutput($child, $child->members($record)),
				$promotionParent,
			);
		}

		return ['public' => $public, 'fetched' => $this->includeSources ? new FetchedRow($values, $relations, coverage: $branch->relationCoverage($record)) : null];
	}

	/** Repeated slots share the destination's children. Computations still run per appearance. */
	private function projectLeaf(Load $child, ResultRecord $owner): mixed
	{
		$id = spl_object_id($child);
		if (! isset($this->lastLeaf[$id])) {
			foreach ($child->getRepresentationSchema()->getBindings() as $node) {
				if ($node instanceof ComputedNode) {
					$this->lastLeaf[$id] = false;

					break;
				}
			}
		} elseif (($this->lastLeaf[$id][0] ?? null) === $owner) {
			return $this->lastLeaf[$id][1];
		}

		[$value] = $this->buildVisibleOutput($child, $child->members($owner));
		if (($this->lastLeaf[$id] ?? null) !== false) {
			$this->lastLeaf[$id] = [$owner, $value];
		}

		return $value;
	}

	/**
	 * Resolve each binding once, before grouping, aliasing or mapping its public value.
	 * @return array{array<string, mixed>, array<int|string, array<string, mixed>>}
	 */
	private function projectScalars(
		LoadBranch $branch,
		ResultRecord $record,
		bool $projectScalars,
		?ResultOccurrence $occurrence,
	): array {
		// Every placement of this target shares its selected logical fields and flat
		// to-one sources. Only link fields and expression results vary per item.
		$links = $occurrence?->sources ?? [];
		$share = $this->includeSources && $branch instanceof Load;
		$shared = $share ? ($this->sharedSources[spl_object_id($branch)][spl_object_id($record)] ?? null) : null;
		$sources = $shared === null ? $links : $links + $shared;
		$public = [];
		$values = [];
		$schema = $branch->getRepresentationSchema();
		$groups = $schema->getGroupedPaths();
		foreach ($schema->getBindings() as $path => $node) {
			if ($node instanceof AbstractRelationNode) {
				continue;
			}
			$visible = $projectScalars && ! ($node instanceof FieldNode && $node->isImplicit());
			$capture = $this->includeSources && $shared === null && $node instanceof FieldNode && ! isset($links[$node->getSourcePathKey()]);
			if (! $visible && ! $capture) {
				continue;
			}

			if ($occurrence !== null && array_key_exists($path, $occurrence->expressions)) {
				$value = $occurrence->expressions[$path];
			} elseif ($node instanceof ObjectNode) {
				$value = [];
			} elseif ($node instanceof ComputedNode) {
				$inputs = [];
				foreach ($node->inputs() as $name) {
					$inputs[$name] = $record->values()[$name];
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

		if ($this->includeSources && $shared === null) {
			if ($share) {
				$this->sharedSources[spl_object_id($branch)][spl_object_id($record)] = $values;
			}
			$sources = $links === [] ? $values : $links + $values;
		}

		return [$public, $sources];
	}

	/**
	 * @return HiddenPromotions
	 */
	private function collectHiddenRecordOutput(
		Load $branch,
		ResultRecord|ResultOccurrence $item,
	): array {
		$record = $item instanceof ResultOccurrence ? $item->target : $item;
		$promoted = [];

		foreach ($branch->getChildren() as $level) {
			$child = $level->result;
			$name = $child->selection->getName();
			$value = $child->members($record);

			if ($child->selection->isVisible()) {
				$items = [];
				foreach (is_array($value) ? $value : ($value === null ? [] : [$value]) as $target) {
					$identity = $target instanceof ResultOccurrence ? $target->identity : spl_object_id($target);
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

			$items = $entry['items'];
			$value = $entry['collection'] ? array_values($items) : ($items === [] ? null : reset($items));
			[$public[$name], $childRow] = $this->buildVisibleOutput($entry['branch'], $value);
			if ($this->includeSources) {
				$relations[$name] = $childRow;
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
