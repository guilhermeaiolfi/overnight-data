<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;

/** Offline schema contributions. Runtime methods opt in with #[On]. */
abstract class Behavior
{
	/** @param array<string, mixed> $options */
	public static function define(Definitions $definitions, ?Collection $collection, array $options): void
	{
	}

	/** @param array<string, mixed> $options */
	public static function validate(Definitions $definitions, ?Collection $collection, array $options): void
	{
	}
}
