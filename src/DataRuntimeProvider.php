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
	private ?DataRuntime $runtime;

	/** @var (Closure(): DataRuntime)|null */
	private ?Closure $factory;

	/**
	 * @param DataRuntime|(Closure(): DataRuntime) $runtime
	 */
	public function __construct(DataRuntime|Closure $runtime)
	{
		if ($runtime instanceof DataRuntime) {
			$this->runtime = $runtime;
			$this->factory = null;
		} else {
			$this->runtime = null;
			$this->factory = $runtime;
		}
	}

	public function get(): DataRuntime
	{
		if ($this->runtime !== null) {
			return $this->runtime;
		}

		$factory = $this->factory;
		if ($factory === null) {
			throw new UnexpectedValueException('DataRuntimeProvider has no runtime or factory configured.');
		}

		$resolved = $factory();
		if (! $resolved instanceof DataRuntime) {
			throw new UnexpectedValueException(sprintf(
				'DataRuntimeProvider factory must return %s, %s returned.',
				DataRuntime::class,
				get_debug_type($resolved),
			));
		}

		$this->runtime = $resolved;
		$this->factory = null;

		return $this->runtime;
	}
}
