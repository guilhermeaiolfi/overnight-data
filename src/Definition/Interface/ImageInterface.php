<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class ImageInterface extends AbstractInterface
{
	private ?string $rootFolder = null;

	protected function exportState(): array
	{
		return [
			'rootFolder' => $this->rootFolder,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('rootFolder', $state)) {
			$this->rootFolder = PlainData::requireNullableString($state, 'rootFolder', static::class);
		}
	}

	public function rootFolder(?string $rootFolder): static
	{
		$this->assertMutable('rootFolder');
		$this->rootFolder = $rootFolder;

		return $this;
	}

	public function getRootFolder(): ?string
	{
		return $this->rootFolder;
	}
}
