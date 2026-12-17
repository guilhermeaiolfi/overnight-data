<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

class IconDisplay extends RawDisplay
{
	protected static function optionSchema(): array
	{
		return parent::optionSchema() + [
			'filled' => ['bool', false],
			'color' => ['?string', null],
		];
	}

	public function filled(bool $filled): static
	{
		return $this->set('filled', $filled);
	}

	public function isFilled(): bool
	{
		return $this->getBool('filled');
	}

	public function color(?string $color): static
	{
		return $this->set('color', $color);
	}

	public function getColor(): ?string
	{
		return $this->getNullableString('color');
	}
}
