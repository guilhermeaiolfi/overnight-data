<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class ToggleInterface extends AbstractInterface
{
	protected ?string $label = null;

	protected ?string $iconOn = null;

	protected ?string $iconOff = null;

	protected ?string $colorOn = null;

	protected ?string $colorOff = null;

	protected function exportState(): array
	{
		return [
			'label' => $this->label,
			'icon_on' => $this->iconOn,
			'icon_off' => $this->iconOff,
			'color_on' => $this->colorOn,
			'color_off' => $this->colorOff,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('label', $state)) {
			$this->label = PlainData::requireNullableString($state, 'label', static::class);
		}
		if (array_key_exists('icon_on', $state)) {
			$this->iconOn = PlainData::requireNullableString($state, 'icon_on', static::class);
		}
		if (array_key_exists('icon_off', $state)) {
			$this->iconOff = PlainData::requireNullableString($state, 'icon_off', static::class);
		}
		if (array_key_exists('color_on', $state)) {
			$this->colorOn = PlainData::requireNullableString($state, 'color_on', static::class);
		}
		if (array_key_exists('color_off', $state)) {
			$this->colorOff = PlainData::requireNullableString($state, 'color_off', static::class);
		}
	}

	public function getLabel(): ?string
	{
		return $this->label;
	}

	public function getIconOn(): ?string
	{
		return $this->iconOn;
	}

	public function getIconOff(): ?string
	{
		return $this->iconOff;
	}

	public function getColorOn(): ?string
	{
		return $this->colorOn;
	}

	public function getColorOff(): ?string
	{
		return $this->colorOff;
	}
}
