<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

class BooleanDisplay extends RawDisplay
{
	protected static function optionSchema(): array
	{
		return parent::optionSchema() + [
			'labelOn' => ['?string', null],
			'labelOff' => ['?string', null],
			'iconOn' => ['?string', null],
			'iconOff' => ['?string', null],
			'colorOn' => ['?string', null],
			'colorOff' => ['?string', null],
		];
	}

	public function labelOn(?string $label): static
	{
		return $this->set('labelOn', $label);
	}

	public function getLabelOn(): ?string
	{
		return $this->getNullableString('labelOn');
	}

	public function labelOff(?string $label): static
	{
		return $this->set('labelOff', $label);
	}

	public function getLabelOff(): ?string
	{
		return $this->getNullableString('labelOff');
	}

	public function iconOn(?string $icon): static
	{
		return $this->set('iconOn', $icon);
	}

	public function getIconOn(): ?string
	{
		return $this->getNullableString('iconOn');
	}

	public function iconOff(?string $icon): static
	{
		return $this->set('iconOff', $icon);
	}

	public function getIconOff(): ?string
	{
		return $this->getNullableString('iconOff');
	}

	public function colorOn(?string $color): static
	{
		return $this->set('colorOn', $color);
	}

	public function getColorOn(): ?string
	{
		return $this->getNullableString('colorOn');
	}

	public function colorOff(?string $color): static
	{
		return $this->set('colorOff', $color);
	}

	public function getColorOff(): ?string
	{
		return $this->getNullableString('colorOff');
	}
}
