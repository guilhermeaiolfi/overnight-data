<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\Internal\PlainData;

class FormattedDisplay extends RawDisplay
{
	private ?string $color = null;

	private ?string $font = null;

	private ?bool $italic = null;

	private ?bool $bold = null;

	private ?string $prefix = null;

	private ?string $suffix = null;

	private ?string $background = null;

	private ?string $icon = null;

	protected function exportState(): array
	{
		return array_merge(parent::exportState(), [
			'color' => $this->color,
			'font' => $this->font,
			'italic' => $this->italic,
			'bold' => $this->bold,
			'prefix' => $this->prefix,
			'suffix' => $this->suffix,
			'background' => $this->background,
			'icon' => $this->icon,
		]);
	}

	protected function hydrateState(array $state): void
	{
		parent::hydrateState($state);

		if (array_key_exists('color', $state)) {
			$this->color = PlainData::requireNullableString($state, 'color', static::class);
		}
		if (array_key_exists('font', $state)) {
			$this->font = PlainData::requireNullableString($state, 'font', static::class);
		}
		if (array_key_exists('italic', $state)) {
			$this->italic = PlainData::requireNullableBool($state, 'italic', static::class);
		}
		if (array_key_exists('bold', $state)) {
			$this->bold = PlainData::requireNullableBool($state, 'bold', static::class);
		}
		if (array_key_exists('prefix', $state)) {
			$this->prefix = PlainData::requireNullableString($state, 'prefix', static::class);
		}
		if (array_key_exists('suffix', $state)) {
			$this->suffix = PlainData::requireNullableString($state, 'suffix', static::class);
		}
		if (array_key_exists('background', $state)) {
			$this->background = PlainData::requireNullableString($state, 'background', static::class);
		}
		if (array_key_exists('icon', $state)) {
			$this->icon = PlainData::requireNullableString($state, 'icon', static::class);
		}
	}

	public function color(?string $color): static
	{
		$this->assertMutable('color');
		$this->color = $color;

		return $this;
	}

	public function getColor(): ?string
	{
		return $this->color;
	}

	public function font(?string $font): static
	{
		$this->assertMutable('font');
		$this->font = $font;

		return $this;
	}

	public function getFont(): ?string
	{
		return $this->font;
	}

	public function italic(?bool $italic): static
	{
		$this->assertMutable('italic');
		$this->italic = $italic;

		return $this;
	}

	public function getItalic(): ?bool
	{
		return $this->italic;
	}

	public function bold(?bool $bold): static
	{
		$this->assertMutable('bold');
		$this->bold = $bold;

		return $this;
	}

	public function getBold(): ?bool
	{
		return $this->bold;
	}

	public function prefix(?string $prefix): static
	{
		$this->assertMutable('prefix');
		$this->prefix = $prefix;

		return $this;
	}

	public function getPrefix(): ?string
	{
		return $this->prefix;
	}

	public function suffix(?string $suffix): static
	{
		$this->assertMutable('suffix');
		$this->suffix = $suffix;

		return $this;
	}

	public function getSuffix(): ?string
	{
		return $this->suffix;
	}

	public function background(?string $background): static
	{
		$this->assertMutable('background');
		$this->background = $background;

		return $this;
	}

	public function getBackground(): ?string
	{
		return $this->background;
	}

	public function icon(?string $icon): static
	{
		$this->assertMutable('icon');
		$this->icon = $icon;

		return $this;
	}

	public function getIcon(): ?string
	{
		return $this->icon;
	}
}
