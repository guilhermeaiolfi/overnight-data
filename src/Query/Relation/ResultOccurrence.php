<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

/** A displayed item keeps the shared destination and the records specific to this link. */
final readonly class ResultOccurrence
{
	/** @param array<int|string, array<string, mixed>> $sources Logical values indexed by source path. */
	public function __construct(
		public ResultRecord $target,
		public string $identity,
		public array $sources,
		public array $expressions = [],
	) {
	}

	public function withTarget(ResultRecord $target): self
	{
		return $target === $this->target ? $this : new self($target, $this->identity, $this->sources, $this->expressions);
	}
}
