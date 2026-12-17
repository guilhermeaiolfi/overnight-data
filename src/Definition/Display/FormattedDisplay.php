<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\Internal\PlainData;

class FormattedDisplay extends RawDisplay
{
	protected ?string $color = null;

	protected ?string $font = null;

	protected ?bool $italic = null;

	protected ?bool $bold = null;

	protected ?string $prefix = null;

	protected ?string $suffix = null;

	protected ?string $background = null;

	protected ?string $icon = null;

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

	public function getColor(): ?string
	{
		return $this->color;
	}

	public function getFont(): ?string
	{
		return $this->font;
	}

	public function getItalic(): ?bool
	{
		return $this->italic;
	}

	public function getBold(): ?bool
	{
		return $this->bold;
	}

	public function getPrefix(): ?string
	{
		return $this->prefix;
	}

	public function getSuffix(): ?string
	{
		return $this->suffix;
	}

	public function getBackground(): ?string
	{
		return $this->background;
	}

	public function getIcon(): ?string
	{
		return $this->icon;
	}
}
