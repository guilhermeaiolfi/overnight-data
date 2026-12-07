<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\ORM\Persistence\Validation\DeletionConflictRule;
use ON\Data\ORM\Persistence\Validation\FlushPlanRuleInterface;
use ON\Data\ORM\Persistence\Validation\ImmutablePrimaryKeyRule;
use ON\Data\ORM\Persistence\Validation\ResolvableKeyReferenceRule;

final class FlushPlanValidator
{
	/** @var list<FlushPlanRuleInterface> */
	private readonly array $rules;

	/**
	 * @param list<FlushPlanRuleInterface>|null $rules
	 */
	public function __construct(?array $rules = null)
	{
		$this->rules = $rules === null ? self::defaultRules() : array_values($rules);
	}

	/**
	 * @return list<FlushPlanRuleInterface>
	 */
	public static function defaultRules(): array
	{
		return [
			new DeletionConflictRule(),
			new ImmutablePrimaryKeyRule(),
			new ResolvableKeyReferenceRule(),
		];
	}

	/**
	 * @return list<FlushPlanRuleInterface>
	 */
	public function getRules(): array
	{
		return $this->rules;
	}

	public function validate(FlushPlan $plan): void
	{
		foreach ($this->rules as $rule) {
			$rule->validate($plan);
		}
	}
}
