<?php

declare(strict_types=1);

namespace ON\Data\Definition\Collection;

use ON\Data\Definition\Field\FieldInterface;

/**
 * @internal
 *
 * @phpstan-type CollectionSources array<int|string, non-empty-list<FieldInterface>>
 */
interface ComputedCollectionProviderInterface
{
	public function getComputedCollectionName(): ?string;

	/** @return CollectionSources */
	public function getComputedSources(): array;
}
