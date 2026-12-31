<?php

declare(strict_types=1);

namespace ON\Data\Schema;

/** A composable selection request resolved into zero, one, or more ordered representation nodes. */
interface SelectionInterface
{
	/** @return list<RepresentationNodeInterface> */
	public function resolve(SelectionContext $context): array;
}
