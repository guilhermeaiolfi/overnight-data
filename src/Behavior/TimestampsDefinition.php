<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use ON\Data\Definition\Collection\Collection;

final class TimestampsDefinition extends BehaviorDefinition
{
	public function define(Collection $collection, array $options): void
	{
		$collection->field('created_at', 'datetime');
		$collection->field('updated_at', 'datetime');
	}
}
