<?php

declare(strict_types=1);

namespace ON\Data\Record;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use WeakMap;

/**
 * @internal Arrays are partitioned by collection and shared until the first write.
 * Records and keys are immutable. Only the weak deletion markers need a separate copy.
 */
final class StoreState
{
	/** @var array<int, CollectionInterface> Keep indexed collections alive even for empty slices. */
	public array $collections = [];

	/** @var array<int, array<string, Record>> collectionId => hash => Record */
	public array $records = [];

	/** @var array<array-key, true> Identities registered without observing a row. */
	public array $unconfirmed = [];

	/** @var array<int, array<string, array<string, Key>>> collectionId => uniqueSpec => encodedTuple => Key */
	public array $uniqueIndexes = [];

	/** @var array<int, array<string, list<string>>> collectionId => indexSpec => fields (maintained and complete) */
	public array $declaredIndexes = [];

	/** @var array<int, true> Collections whose declared metadata indexes have been seeded. */
	public array $seededIndexes = [];

	/** @var array<int, array<string, array<string, array<int, Key>>>> collectionId => indexSpec => encodedTuple => position => Key */
	public array $secondaryIndexes = [];

	/** @var array<int, array<string, array<string, true>>> Slices with out-of-order insertions. */
	public array $unorderedSlices = [];

	public int $nextPosition = 0;

	/** @var array<int, array<string, array<string, RelationCoverage>>> collectionId => indexSpec => encodedTuple => coverage */
	public array $sliceCoverage = [];

	/** @var array<int, array<string, int>> Positions survive changes to indexed tuples. */
	public array $positions = [];

	/** @var array<int, array<string, array<string, string>>> Reverse indexes for removing a record's previous tuples. */
	public array $uniqueKeysByRow = [];

	/** @var array<int, array<string, array<string, string>>> */
	public array $secondaryKeysByRow = [];

	/** @var WeakMap<Key, true> Deletion follows retained observations without retaining their keys. */
	public WeakMap $deleted;

	public function __construct()
	{
		$this->deleted = new WeakMap();
	}

	public function __clone()
	{
		$this->deleted = clone $this->deleted;
	}
}
