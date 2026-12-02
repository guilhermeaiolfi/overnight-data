<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\ORM\Persistence\Validation\AcyclicRecordDependenciesRule;
use ON\Data\ORM\Persistence\Validation\ConflictingRecordWritesRule;
use ON\Data\ORM\Persistence\Validation\DeletionConflictRule;
use ON\Data\ORM\Persistence\Validation\ImmutablePrimaryKeyRule;
use ON\Data\ORM\Persistence\Validation\PersistencePlanRuleInterface;
use ON\Data\ORM\Persistence\Validation\ResolvableKeyReferenceRule;
use ON\Data\ORM\Record\RecordStateStore;

final class PersistencePlanValidator
{
	/** @var list<PersistencePlanRuleInterface> */
	private readonly array $rules;

	/** @param list<PersistencePlanRuleInterface>|null $rules */
	public function __construct(?array $rules = null)
	{
		$this->rules = $rules ?? self::defaultRules();
	}

	/** @return list<PersistencePlanRuleInterface> */
	public static function defaultRules(): array
	{
		return [
			new DeletionConflictRule(),
			new ConflictingRecordWritesRule(),
			new ImmutablePrimaryKeyRule(),
			new ResolvableKeyReferenceRule(),
			new AcyclicRecordDependenciesRule(),
		];
	}

	public function validate(RelationEffects $effects, RecordStateStore $records): void
	{
		foreach ($this->rules as $rule) {
			$rule->validate($effects, $records);
		}
	}
}
