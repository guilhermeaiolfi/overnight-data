<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class ToggleInterface extends AbstractInterface
{
	private ?string $label = null;

	private ?string $iconOn = null;

	private ?string $iconOff = null;

	private ?string $colorOn = null;

	private ?string $colorOff = null;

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

	public function label(?string $label): static
	{
		$this->assertMutable('label');
		$this->label = $label;

		return $this;
	}

	public function getLabel(): ?string
	{
		return $this->label;
	}

	public function iconOn(?string $icon): static
	{
		$this->assertMutable('iconOn');
		$this->iconOn = $icon;

		return $this;
	}

	public function getIconOn(): ?string
	{
		return $this->iconOn;
	}

	public function iconOff(?string $icon): static
	{
		$this->assertMutable('iconOff');
		$this->iconOff = $icon;

		return $this;
	}

	public function getIconOff(): ?string
	{
		return $this->iconOff;
	}

	public function colorOn(?string $color): static
	{
		$this->assertMutable('colorOn');
		$this->colorOn = $color;

		return $this;
	}

	public function getColorOn(): ?string
	{
		return $this->colorOn;
	}

	public function colorOff(?string $color): static
	{
		$this->assertMutable('colorOff');
		$this->colorOff = $color;

		return $this;
	}

	public function getColorOff(): ?string
	{
		return $this->colorOff;
	}
}
