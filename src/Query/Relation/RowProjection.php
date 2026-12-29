<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Mapper\Support\ArrayPathExpander;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RepresentationSchema;

/** @internal Public placements and private SQL slots for one detached result row. */
final readonly class RowProjection
{
	/** @var list<array{non-empty-list<string>, string|ComputedNode|null, array<string, string>}> */
	private array $slots;

	public function __construct(RepresentationSchema $schema, FetchColumns $columns)
	{
		$slots = [];
		$fields = $columns->fields();
		$bindings = $schema->getBindings();
		foreach ($schema->getPublicPlacements() as [$path, $segments, $group]) {
			$node = $bindings[$path];
			$inputs = [];
			if ($group) {
				$slot = null;
			} elseif ($node instanceof ComputedNode) {
				$slot = $node;
				foreach ($node->getInputs() as $name => $input) {
					$field = $input->getFieldName();
					$inputs[$name] = ($input->isRootSource()
						? $fields[$field] ?? null
						: $columns->privateAlias($input->getSourcePathKey(), $field))
						?? throw LoadRuntimeException::missingRecordField($name);
				}
			} else {
				$slot = ($node instanceof FieldNode && $node->isRootSource()
					? $fields[$node->getFieldName()] ?? null
					: $columns->projectionAlias($path))
					?? throw LoadRuntimeException::missingRecordField($path);
			}
			$slots[] = [$segments ?? [$path], $slot, $inputs];
		}
		$this->slots = $slots;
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
