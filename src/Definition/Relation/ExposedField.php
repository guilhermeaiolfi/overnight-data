<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Field\FieldInterface;

/** A field supplied by a link on the way to the displayed record. */
final readonly class ExposedField
{
	public CollectionInterface $collection;

	public function __construct(
		public RelationInterface $source,
		public FieldInterface $field,
		public bool $writable = false,
	) {
		$owner = $field->getParent();
		if (! $owner instanceof CollectionInterface || $source->getRelationPath()->resolveStep(0)->target !== $owner || $owner->getField($field->getName()) !== $field) {
			throw new RelationException("Invalid source for exposed field '{$field->getName()}'.");
		}
		$this->collection = $owner;
	}
}
