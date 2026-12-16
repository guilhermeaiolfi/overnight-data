<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\Internal\PlainData;

class DatetimeDisplay extends RawDisplay
{
	private string $format = 'long';

	protected function exportState(): array
	{
		return array_merge(parent::exportState(), [
			'format' => $this->format,
		]);
	}

	protected function hydrateState(array $state): void
	{
		parent::hydrateState($state);

		if (array_key_exists('format', $state)) {
			$this->format = PlainData::requireString($state, 'format', static::class);
		}
	}

	public function format(string $format): static
	{
		$this->assertMutable('format');
		$this->format = $format;

		return $this;
	}

	public function getFormat(): string
	{
		return $this->format;
	}
}
