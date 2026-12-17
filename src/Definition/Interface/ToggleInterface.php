<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

class ToggleInterface extends AbstractInterface
{
	protected static function optionSchema(): array
	{
		return [
			'label' => ['?string', null],
			'icon_on' => ['?string', null],
			'icon_off' => ['?string', null],
			'color_on' => ['?string', null],
			'color_off' => ['?string', null],
		];
	}

	public function label(?string $label): static
	{
		return $this->set('label', $label);
	}

	public function getLabel(): ?string
	{
		return $this->getNullableString('label');
	}

	public function iconOn(?string $icon): static
	{
		return $this->set('icon_on', $icon);
	}

	public function getIconOn(): ?string
	{
		return $this->getNullableString('icon_on');
	}

	public function iconOff(?string $icon): static
	{
		return $this->set('icon_off', $icon);
	}

	public function getIconOff(): ?string
	{
		return $this->getNullableString('icon_off');
	}

	public function colorOn(?string $color): static
	{
		return $this->set('color_on', $color);
	}

	public function getColorOn(): ?string
	{
		return $this->getNullableString('color_on');
	}

	public function colorOff(?string $color): static
	{
		return $this->set('color_off', $color);
	}

	public function getColorOff(): ?string
	{
		return $this->getNullableString('color_off');
	}
}
