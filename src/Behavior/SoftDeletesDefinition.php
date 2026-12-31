<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use ON\Data\Definition\Collection\Collection;

final class SoftDeletesDefinition extends BehaviorDefinition
{
	public static function getField(array $options): string
	{
		return $options['field'] ?? 'deleted_at';
	}

	public function define(Collection $collection, array $options): void
	{
		$collection->field(self::getField($options), 'datetime')->nullable(true);
	}
}
