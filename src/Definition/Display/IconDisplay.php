<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\Internal\PlainData;

class IconDisplay extends RawDisplay
{
	protected bool $filled = false;

	protected ?string $color = null;

	protected function exportState(): array
	{
		return array_merge(parent::exportState(), [
			'filled' => $this->filled,
			'color' => $this->color,
		]);
	}

	protected function hydrateState(array $state): void
	{
		parent::hydrateState($state);

		if (array_key_exists('filled', $state)) {
			$this->filled = PlainData::requireBool($state, 'filled', static::class);
		}
		if (array_key_exists('color', $state)) {
			$this->color = PlainData::requireNullableString($state, 'color', static::class);
		}
	}

	public function isFilled(): bool
	{
		return $this->filled;
	}

	public function getColor(): ?string
	{
		return $this->color;
	}
}
