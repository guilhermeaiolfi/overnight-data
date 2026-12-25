<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Exception\RelationException;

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
		if (! $source->isBuilt()) {
			return;
		}
		foreach ($keys->getPairs() as ['left' => $left, 'right' => $right]) {
			if (! $source->hasField($left) || ! $target->hasField($right)) {
				throw new RelationException("Unknown field in relation key '{$source->getName()}.{$left}' to '{$target->getName()}.{$right}'.");
			}
		}
	}
}
