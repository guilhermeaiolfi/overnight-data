<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

class DatetimeInterface extends AbstractInterface
{
	protected static function optionSchema(): array
	{
		return [
			'include_seconds' => ['bool', false],
			'use24hformat' => ['bool', false],
		];
	}

	public function use24hFormat(bool $use24hFormat): static
	{
		return $this->set('use24hformat', $use24hFormat);
	}

	public function is24hFormat(): bool
	{
		return $this->getBool('use24hformat');
	}

	public function includeSeconds(bool $includeSeconds): static
	{
		return $this->set('include_seconds', $includeSeconds);
	}

	public function hasSeconds(): bool
	{
		return $this->getBool('include_seconds');
	}
}
