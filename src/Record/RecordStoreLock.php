<?php

declare(strict_types=1);

namespace ON\Data\Record;

use Closure;
use ON\Data\Key;

/** @internal Exclusive lock handle returned by {@see RecordStore::lock()}. */
final class RecordStoreLock
{
	/**
	 * @param Closure(Key): Record $identify
	 * @param Closure(): void $release
	 * @param Closure(): bool $isActive
	 */
	public function __construct(
		private readonly Closure $identify,
		private readonly Closure $release,
		private readonly Closure $isActive,
	) {
	}

	public function isActive(): bool
	{
		return ($this->isActive)();
	}

	public function identify(Key $key): Record
	{
		return ($this->identify)($key);
	}

	public function release(): void
	{
		($this->release)();
	}
}
