<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\Internal\PlainData;

class ImageDisplay extends RawDisplay
{
	private bool $displayAsCircle = false;

	protected function exportState(): array
	{
		return array_merge(parent::exportState(), [
			'displayAsCircle' => $this->displayAsCircle,
		]);
	}

	protected function hydrateState(array $state): void
	{
		parent::hydrateState($state);

		if (array_key_exists('displayAsCircle', $state)) {
			$this->displayAsCircle = PlainData::requireBool($state, 'displayAsCircle', static::class);
		}
	}

	public function displayAsCircle(bool $displayAsCircle): static
	{
		$this->assertMutable('displayAsCircle');
		$this->displayAsCircle = $displayAsCircle;

		return $this;
	}

	public function shouldDisplayAsCircle(): bool
	{
		return $this->displayAsCircle;
	}
}
