<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableToggleInterface extends ToggleInterface implements MutableDefinitionInterface
{
	use MutableInterfaceTrait;

	public function label(?string $label): static
	{
		$this->label = $label;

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
		return ToggleInterface::class;
	}
}
