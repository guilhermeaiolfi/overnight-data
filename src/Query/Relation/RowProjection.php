<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Mapper\Support\ArrayPathExpander;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\RepresentationNodeInterface;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\ValueNodeInterface;

/** @internal Public placements and private SQL slots for one detached result row. */
final readonly class RowProjection
{
	/** @var list<array{non-empty-list<string>, string|ComputedNode|null, array<string, string>}> */
	private array $slots;

	public function __construct(RepresentationSchema $schema, FetchColumns $columns)
	{
		$slots = [];
		self::collectSlots($schema->getNodes(), [], $columns->getFields(), $columns, $slots);
		$this->slots = $slots;
	}

	/**
	 * @param array<string, RepresentationNodeInterface> $nodes
	 * @param list<string> $prefix
	 * @param array<string, string> $fields
	 * @param list<array{non-empty-list<string>, string|ComputedNode|null, array<string, string>}> $slots
	 */
	private static function collectSlots(
		array $nodes,
		array $prefix,
		array $fields,
		FetchColumns $columns,
		array &$slots,
	): void {
		foreach ($nodes as $name => $node) {
			if (! $node instanceof ValueNodeInterface || ! $node->isPublic()) {
				continue;
			}
			$segments = [...$prefix, $name];
			if ($node instanceof ObjectNode) {
				$slots[] = [$segments, null, []];
				self::collectSlots($node->children, $segments, $fields, $columns, $slots);

				continue;
			}
			$inputs = [];
			if ($node instanceof ComputedNode) {
				$slot = $node;
				foreach ($node->getInputs() as $inputName => $input) {
					$field = $input->getFieldName();
					$inputs[$inputName] = ($input->isRootSource()
						? $fields[$field] ?? null
						: $columns->getPrivateAlias($input->getSourcePathKey(), $field))
						?? throw LoadRuntimeException::missingRecordField($inputName);
				}
			} else {
				$path = $node->getPath();
				$slot = ($node instanceof FieldNode && $node->isRootSource()
					? $fields[$node->getFieldName()] ?? null
					: $columns->getProjectionAlias($path))
					?? throw LoadRuntimeException::missingRecordField($path);
			}
			$slots[] = [$segments, $slot, $inputs];
		}
	}

	/**
	 * @param iterable<int, array<string, mixed>> $rows
	 * @return iterable<int, array<string, mixed>>
	 */
	public function project(iterable $rows): iterable
	{
		foreach ($rows as $row) {
			$result = [];
			foreach ($this->slots as [$segments, $slot, $inputs]) {
				if ($slot === null) {
					$value = [];
				} elseif (is_string($slot)) {
					if (! array_key_exists($slot, $row)) {
						continue;
					}
					$value = $row[$slot];
				} else {
					$values = [];
					foreach ($inputs as $name => $alias) {
						if (! array_key_exists($alias, $row)) {
							throw LoadRuntimeException::missingRecordField($name);
						}
						$values[$name] = $row[$alias];
					}
					$value = $slot->evaluate($values);
				}
				ArrayPathExpander::assignPath($result, $segments, $value);
			}

			yield $result;
		}
	}
}
