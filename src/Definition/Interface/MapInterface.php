<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class MapInterface extends AbstractInterface
{
	private ?string $defaultView = null;

	protected function exportState(): array
	{
		return [
			'default_view' => $this->defaultView,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('default_view', $state)) {
			$this->defaultView = PlainData::requireNullableString($state, 'default_view', static::class);
		}
	}

	public function defaultView(?string $defaultView): static
	{
		$this->assertMutable('defaultView');
		$this->defaultView = $defaultView;

		return $this;
	}

	public function getDefaultView(): ?string
	{
		return $this->defaultView;
	}
}
