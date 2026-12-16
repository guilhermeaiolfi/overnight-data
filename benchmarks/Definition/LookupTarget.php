<?php

declare(strict_types=1);

namespace Benchmarks\ON\Data\Definition;

final readonly class LookupTarget
{
	public function __construct(
		public string $collection,
		public string $field,
		public string $relation,
		public bool $hasUiPlugin,
	) {
	}
}
