<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableDatetimeDisplay extends DatetimeDisplay implements MutableDefinitionInterface
{
	use MutableDisplayTrait;

	public function format(string $format): static
	{
		$this->format = $format;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return DatetimeDisplay::class;
	}
}
