<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

class ColorInterface extends AbstractInterface
{
	protected static function optionSchema(): array
	{
		return [
			'presets' => ['array', []],
			'opacity' => ['bool', false],
		];
	}

	/**
	 * @param array<array-key, mixed> $presets
	 */
	public function presets(array $presets): static
	{
		return $this->set('presets', $presets);
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getPresets(): array
	{
		return $this->getArray('presets');
	}

	public function opacity(bool $opacity): static
	{
		return $this->set('opacity', $opacity);
	}

	public function getOpacity(): bool
	{
		return $this->getBool('opacity');
	}
}
