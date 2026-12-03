<?php

declare(strict_types=1);

namespace ON\Data\Definition\Collection;

/** @internal Supplies collection metadata derived from canonical definitions. */
interface DerivedCollectionProviderInterface
{
	public function getDerivedCollectionName(): ?string;

	/** @return array{definition: array<string, mixed>, inputs: list<mixed>} */
	public function deriveCollection(): array;
}
