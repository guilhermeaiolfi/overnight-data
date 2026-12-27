<?php

declare(strict_types=1);

namespace ON\Data\Query\Scope;

use BackedEnum;
use Closure;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Tag\QueryTags;

final readonly class Scope
{
	public string $name;

	/**
	 * @param Closure(FieldSourceInterface): ConditionInterface $predicate
	 */
	public function __construct(
		BackedEnum|string $name,
		private Closure $predicate,
		public bool $required = false,
		public bool $restrictsMembership = true,
	) {
		$this->name = QueryTags::normalizeTag($name);
	}

	public function condition(FieldSourceInterface $source): ConditionInterface
	{
		return ($this->predicate)($source);
	}
}
