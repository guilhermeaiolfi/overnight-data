<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\Internal\PlainData;

class LabelsDisplay extends RawDisplay
{
	protected bool $formatEachLabel = true;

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

	public function isFormatEachLabel(): bool
	{
		return $this->formatEachLabel;
	}
}
