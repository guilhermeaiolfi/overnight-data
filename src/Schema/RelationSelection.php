<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\RelationInterface;

/** The definition supplies the cardinality and the context for selecting children. */
final readonly class RelationSelection implements SelectionInterface
{
	/** @param array<array-key, string|FieldInterface|SelectionInterface|array<array-key, mixed>> $children */
	public function __construct(
		private string|RelationInterface $relation,
		public array $children,
		private ?string $as = null,
	) {
	}

	public function compile(SelectionContext $context): array
	{
		return [$context->relation($this->relation, $this->children, $this->as)];
	}
}
