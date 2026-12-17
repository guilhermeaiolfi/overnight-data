<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableIconDisplay extends IconDisplay implements MutableDefinitionInterface
{
	use MutableDisplayTrait;

	public function filled(bool $filled): static
	{
		$this->filled = $filled;

		return $this;
	}

	public function color(?string $color): static
	{
		$this->color = $color;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return IconDisplay::class;
	}
}
