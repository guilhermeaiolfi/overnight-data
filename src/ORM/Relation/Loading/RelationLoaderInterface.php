<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Loading;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;

/** A navegação em memória é independente do executor das consultas. */
interface RelationLoaderInterface
{
	/**
	 * Navigates already-known links in memory using only RowIndexInterface (zero ORM dependency).
	 *
	 * @template TRow
	 * @param TRow $ownerRow
	 * @param RowIndexInterface<TRow> $index
	 * @return array{members: list<TRow>, coverage: RelationCoverage}
	 */
	public function navigate(RelationInterface $relation, mixed $ownerRow, RowIndexInterface $index): array;
}
