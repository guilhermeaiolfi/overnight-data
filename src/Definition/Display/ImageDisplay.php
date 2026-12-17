<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

class ImageDisplay extends RawDisplay
{
	protected static function optionSchema(): array
	{
		return parent::optionSchema() + [
			'displayAsCircle' => ['bool', false],
		];
	}

	public function displayAsCircle(bool $displayAsCircle): static
	{
		return $this->set('displayAsCircle', $displayAsCircle);
	}

	public function shouldDisplayAsCircle(): bool
	{
		return $this->getBool('displayAsCircle');
	}
}
