<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use Countable;
use IteratorAggregate;

/**
 * Read-only contract for a collection's relation map.
 *
 * @extends IteratorAggregate<string, RelationInterface>
 */
interface RelationMapInterface extends IteratorAggregate, Countable
{
	public function has(string $name): bool;

	public function get(string $name): RelationInterface;

	/**
	 * @return list<string>
	 */
	public function getNames(): array;
}
