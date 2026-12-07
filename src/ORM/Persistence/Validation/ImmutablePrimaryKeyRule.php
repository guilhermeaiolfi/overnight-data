<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Validation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\FlushPlan;
use ON\Data\ORM\Persistence\RowEffectOperation;

final class ImmutablePrimaryKeyRule implements FlushPlanRuleInterface
{
	public function validate(FlushPlan $plan): void
	{
		foreach ($plan->getWrites() as $write) {
			if ($write->operation !== RowEffectOperation::Update || ! $write->collection->hasPrimaryKey()) {
				continue;
			}

			foreach ($write->collection->getPrimaryKey() as $pkField) {
				if (! array_key_exists($pkField, $write->values)) {
					continue;
				}

				throw new StateException(sprintf(
					"Cannot edit primary key field '%s.%s' on existing record via %s.",
					$write->collection->getName(),
					$pkField,
					$write->fieldOrigins[$pkField] ?? implode(', ', $write->origins),
				));
			}
		}
	}
}
