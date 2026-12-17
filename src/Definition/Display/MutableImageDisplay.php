<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableImageDisplay extends ImageDisplay implements MutableDefinitionInterface
{
	use MutableDisplayTrait;

	public function displayAsCircle(bool $displayAsCircle): static
	{
		$this->displayAsCircle = $displayAsCircle;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return ImageDisplay::class;
	}
}
