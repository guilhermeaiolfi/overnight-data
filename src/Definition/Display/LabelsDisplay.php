<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

class LabelsDisplay extends RawDisplay
{
	protected static function optionSchema(): array
	{
		return parent::optionSchema() + [
			'formatEachLabel' => ['bool', true],
		];
	}

	public function formatEachLabel(bool $formatEachLabel): static
	{
		return $this->set('formatEachLabel', $formatEachLabel);
	}

	public function isFormatEachLabel(): bool
	{
		return $this->getBool('formatEachLabel', true);
	}
}
