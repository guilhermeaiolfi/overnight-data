<?php

declare(strict_types=1);

namespace ON\Data\Query\Condition;

final readonly class ConditionItem
{
	public function __construct(
		private ConditionInterface $condition,
		private ConditionTag $tag = ConditionTag::USER,
	) {
	}

	public function getCondition(): ConditionInterface
	{
		return $this->condition;
	}

	public function getTag(): ConditionTag
	{
		return $this->tag;
	}

	public function hasTag(ConditionTag $tag): bool
	{
		return $this->tag === $tag;
	}

	public function withTag(ConditionTag $tag): self
	{
		return new self($this->condition, $tag);
	}

	public function withCondition(ConditionInterface $condition): self
	{
		return new self($condition, $this->tag);
	}
}
