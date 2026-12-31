<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\CollectionHook;
use ON\Data\Definition\Definitions;

/** @internal Built-ins expand an unfiltered definition declaration into collection defaults. */
trait AppliesToCollections
{
	public static function define(Definitions $definitions, ?Collection $collection, array $options): void
	{
		if ($collection !== null) {
			self::defineCollection($collection, $options);

			return;
		}

		$definitions->without(self::class);
		$definitions->on(CollectionHook::Define, static function (Collection $collection) use ($options): void {
			if (! $collection->isHidden() && ! $collection->isGenerated()) {
				$collection->use(self::class, $options);
			}
		});
	}
}
