<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use InvalidArgumentException;
use ON\Data\Definition\Collection\Collection;

final class BlameableDefinition extends BehaviorDefinition
{
	public function define(Collection $collection, array $options): void
	{
		$type = $options['type'] ?? 'int';
		if (! is_string($type) || trim($type) === '') {
			throw new InvalidArgumentException('Blameable type must be a non-empty string.');
		}

		$collection->field('created_by', $type)->nullable(true);
		$collection->field('updated_by', $type)->nullable(true);
	}
}
