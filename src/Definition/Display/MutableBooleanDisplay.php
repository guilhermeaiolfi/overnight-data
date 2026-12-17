<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableBooleanDisplay extends BooleanDisplay implements MutableDefinitionInterface
{
	use MutableDisplayTrait;

	public function labelOn(?string $label): static
	{
		$this->labelOn = $label;

		return $this;
	}

	public function labelOff(?string $label): static
	{
		$this->labelOff = $label;

		return $this;
	}

	public function iconOn(?string $icon): static
	{
		$this->iconOn = $icon;

		return $this;
	}

	public function iconOff(?string $icon): static
	{
		$this->iconOff = $icon;

		return $this;
	}

	public function colorOn(?string $color): static
	{
		$this->colorOn = $color;

		return $this;
	}

	public function colorOff(?string $color): static
	{
		$this->colorOff = $color;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return BooleanDisplay::class;
	}
}
