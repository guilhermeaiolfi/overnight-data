<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class DatetimeInterface extends AbstractInterface
{
	protected bool $includeSeconds = false;

	protected bool $use24hFormat = false;

	protected function exportState(): array
	{
		return [
			'include_seconds' => $this->includeSeconds,
			'use24hformat' => $this->use24hFormat,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('include_seconds', $state)) {
			$this->includeSeconds = PlainData::requireBool($state, 'include_seconds', static::class);
		}
		if (array_key_exists('use24hformat', $state)) {
			$this->use24hFormat = PlainData::requireBool($state, 'use24hformat', static::class);
		}
	}

	public function is24hFormat(): bool
	{
		return $this->use24hFormat;
	}

	public function hasSeconds(): bool
	{
		return $this->includeSeconds;
	}
}
