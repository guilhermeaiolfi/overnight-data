<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableLabelsDisplay extends LabelsDisplay implements MutableDefinitionInterface
{
	use MutableDisplayTrait;

	public function formatEachLabel(bool $formatEachLabel): static
	{
		$this->formatEachLabel = $formatEachLabel;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return LabelsDisplay::class;
	}
}
