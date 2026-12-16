<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\Internal\PlainData;

class LabelsDisplay extends RawDisplay
{
	private bool $formatEachLabel = true;

	protected function exportState(): array
	{
		return array_merge(parent::exportState(), [
			'formatEachLabel' => $this->formatEachLabel,
		]);
	}

	protected function hydrateState(array $state): void
	{
		parent::hydrateState($state);

		if (array_key_exists('formatEachLabel', $state)) {
			$this->formatEachLabel = PlainData::requireBool($state, 'formatEachLabel', static::class);
		}
	}

	public function formatEachLabel(bool $formatEachLabel): static
	{
		$this->assertMutable('formatEachLabel');
		$this->formatEachLabel = $formatEachLabel;

		return $this;
	}

	public function isFormatEachLabel(): bool
	{
		return $this->formatEachLabel;
	}
}
