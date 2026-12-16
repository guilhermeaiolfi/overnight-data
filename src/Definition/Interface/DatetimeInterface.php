<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class DatetimeInterface extends AbstractInterface
{
	private bool $includeSeconds = false;

	private bool $use24hFormat = false;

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

	public function use24hFormat(bool $use24hFormat): static
	{
		$this->assertMutable('use24hFormat');
		$this->use24hFormat = $use24hFormat;

		return $this;
	}

	public function is24hFormat(): bool
	{
		return $this->use24hFormat;
	}

	public function includeSeconds(bool $includeSeconds): static
	{
		$this->assertMutable('includeSeconds');
		$this->includeSeconds = $includeSeconds;

		return $this;
	}

	public function hasSeconds(): bool
	{
		return $this->includeSeconds;
	}
}
