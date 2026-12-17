<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\MutableDefinitionInterface;

class MutableColorInterface extends ColorInterface implements MutableDefinitionInterface
{
	use MutableInterfaceTrait;

	/**
	 * @param array<array-key, mixed> $presets
	 */
	public function presets(array $presets): static
	{
		$this->presets = PlainData::sanitizeArray($presets, static::class . '.presets');

		return $this;
	}

	public function opacity(bool $opacity): static
	{
		$this->opacity = $opacity;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return ColorInterface::class;
	}
}
