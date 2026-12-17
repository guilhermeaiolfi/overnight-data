<?php

declare(strict_types=1);

namespace ON\Data;

use Closure;
use UnexpectedValueException;

/**
 * Lazily supplies and memoizes a {@see DataRuntime} so offline definition builds
 * never open database connections.
 */
final class DataRuntimeProvider
{
	/** @param DataRuntime|(Closure(): DataRuntime) $runtime */
	public function __construct(private DataRuntime|Closure $runtime)
	{
	}

	public function get(): DataRuntime
	{
		if ($this->runtime instanceof DataRuntime) {
			return $this->runtime;
		}

		$resolved = ($this->runtime)();
		if (! $resolved instanceof DataRuntime) {
			throw new UnexpectedValueException(sprintf(
				'DataRuntimeProvider factory must return %s, %s returned.',
				DataRuntime::class,
				get_debug_type($resolved),
			));
		}

		return $this->runtime = $resolved;
	}
}
