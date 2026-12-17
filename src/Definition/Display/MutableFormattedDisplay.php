<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableFormattedDisplay extends FormattedDisplay implements MutableDefinitionInterface
{
	use MutableDisplayTrait;

	public function color(?string $color): static
	{
		$this->color = $color;

		return $this;
	}

	public function font(?string $font): static
	{
		$this->font = $font;

		return $this;
	}

	public function italic(?bool $italic): static
	{
		$this->italic = $italic;

		return $this;
	}

	public function bold(?bool $bold): static
	{
		$this->bold = $bold;

		return $this;
	}

	public function prefix(?string $prefix): static
	{
		$this->prefix = $prefix;

		return $this;
	}

	public function suffix(?string $suffix): static
	{
		$this->suffix = $suffix;

		return $this;
	}

	public function background(?string $background): static
	{
		$this->background = $background;

		return $this;
	}

	public function icon(?string $icon): static
	{
		$this->icon = $icon;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return FormattedDisplay::class;
	}
}
