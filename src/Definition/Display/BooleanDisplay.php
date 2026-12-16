<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\Internal\PlainData;

class BooleanDisplay extends RawDisplay
{
	private ?string $labelOn = null;

	private ?string $labelOff = null;

	private ?string $iconOn = null;

	private ?string $iconOff = null;

	private ?string $colorOn = null;

	private ?string $colorOff = null;

	protected function exportState(): array
	{
		return array_merge(parent::exportState(), [
			'labelOn' => $this->labelOn,
			'labelOff' => $this->labelOff,
			'iconOn' => $this->iconOn,
			'iconOff' => $this->iconOff,
			'colorOn' => $this->colorOn,
			'colorOff' => $this->colorOff,
		]);
	}

	protected function hydrateState(array $state): void
	{
		parent::hydrateState($state);

		if (array_key_exists('labelOn', $state)) {
			$this->labelOn = PlainData::requireNullableString($state, 'labelOn', static::class);
		}
		if (array_key_exists('labelOff', $state)) {
			$this->labelOff = PlainData::requireNullableString($state, 'labelOff', static::class);
		}
		if (array_key_exists('iconOn', $state)) {
			$this->iconOn = PlainData::requireNullableString($state, 'iconOn', static::class);
		}
		if (array_key_exists('iconOff', $state)) {
			$this->iconOff = PlainData::requireNullableString($state, 'iconOff', static::class);
		}
		if (array_key_exists('colorOn', $state)) {
			$this->colorOn = PlainData::requireNullableString($state, 'colorOn', static::class);
		}
		if (array_key_exists('colorOff', $state)) {
			$this->colorOff = PlainData::requireNullableString($state, 'colorOff', static::class);
		}
	}

	public function labelOn(?string $label): static
	{
		$this->assertMutable('labelOn');
		$this->labelOn = $label;

		return $this;
	}

	public function getLabelOn(): ?string
	{
		return $this->labelOn;
	}

	public function labelOff(?string $label): static
	{
		$this->assertMutable('labelOff');
		$this->labelOff = $label;

		return $this;
	}

	public function getLabelOff(): ?string
	{
		return $this->labelOff;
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
