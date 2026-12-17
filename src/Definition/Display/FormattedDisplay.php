<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

class FormattedDisplay extends RawDisplay
{
	protected static function optionSchema(): array
	{
		return parent::optionSchema() + [
			'color' => ['?string', null],
			'font' => ['?string', null],
			'italic' => ['?bool', null],
			'bold' => ['?bool', null],
			'prefix' => ['?string', null],
			'suffix' => ['?string', null],
			'background' => ['?string', null],
			'icon' => ['?string', null],
		];
	}

	public function color(?string $color): static
	{
		return $this->set('color', $color);
	}

	public function getColor(): ?string
	{
		return $this->getNullableString('color');
	}

	public function font(?string $font): static
	{
		return $this->set('font', $font);
	}

	public function getFont(): ?string
	{
		return $this->getNullableString('font');
	}

	public function italic(?bool $italic): static
	{
		return $this->set('italic', $italic);
	}

	public function getItalic(): ?bool
	{
		return $this->getNullableBool('italic');
	}

	public function bold(?bool $bold): static
	{
		return $this->set('bold', $bold);
	}

	public function getBold(): ?bool
	{
		return $this->getNullableBool('bold');
	}

	public function prefix(?string $prefix): static
	{
		return $this->set('prefix', $prefix);
	}

	public function getPrefix(): ?string
	{
		return $this->getNullableString('prefix');
	}

	public function suffix(?string $suffix): static
	{
		return $this->set('suffix', $suffix);
	}

	public function getSuffix(): ?string
	{
		return $this->getNullableString('suffix');
	}

	public function background(?string $background): static
	{
		return $this->set('background', $background);
	}

	public function getBackground(): ?string
	{
		return $this->getNullableString('background');
	}

	public function icon(?string $icon): static
	{
		return $this->set('icon', $icon);
	}

	public function getIcon(): ?string
	{
		return $this->getNullableString('icon');
	}
}
