<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class ColorInterface extends AbstractInterface
{
	/** @var array<array-key, mixed> */
	protected array $presets = [];

	protected bool $opacity = false;

	protected function exportState(): array
	{
		return [
			'presets' => $this->presets,
			'opacity' => $this->opacity,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('presets', $state)) {
			$this->presets = PlainData::requireArray($state, 'presets', static::class);
		}
		if (array_key_exists('opacity', $state)) {
			$this->opacity = PlainData::requireBool($state, 'opacity', static::class);
		}
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getPresets(): array
	{
		return $this->presets;
	}

	public function getOpacity(): bool
	{
		return $this->opacity;
	}
}
