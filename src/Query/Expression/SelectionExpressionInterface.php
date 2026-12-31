<?php

declare(strict_types=1);

namespace ON\Data\Query\Expression;

use ON\Data\Query\SourceMap;

/** A query selection whose source references must follow the query when copied. */
interface SelectionExpressionInterface
{
	public function getSelectionKey(): string;

	public function rebind(SourceMap $sources): self;
}
