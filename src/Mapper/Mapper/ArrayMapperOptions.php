<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Mapper;

final readonly class ArrayMapperOptions
{
	/** @param bool|list<string> $expandDottedKeys Expand all, none, or only the listed keys. */
	public function __construct(
		private bool|array $expandDottedKeys = true,
	) {
	}

	/** @return list<string>|null Null expands every dotted key. An empty list keeps all keys literal. */
	public function getExpandDottedKeys(): ?array
	{
		return match ($this->expandDottedKeys) {
			true => null,
			false => [],
			default => $this->expandDottedKeys,
		};
	}
}
