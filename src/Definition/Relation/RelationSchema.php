<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Collection\CollectionInterface;

/** One directed link. Keys use logical field names in source-to-target order. */
final readonly class RelationSchema
{
	public function __construct(
		public CollectionInterface $source,
		public CollectionInterface $target,
		public RelationKeyPairing $keys,
		public RelationCardinality $cardinality,
		public ReferenceSide $referenceSide,
	) {
		// Mutable definitions can still be waiting for generated foreign keys.
		if ($source->isBuilt()) {
			$keys->assertCompatible($source, $target);
		}
	}
}
