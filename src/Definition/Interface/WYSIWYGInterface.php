<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class WYSIWYGInterface extends AbstractInterface
{
	/** @var array<array-key, mixed> */
	private array $toolbar = [];

	private string $folder = 'root';

	private int $limit = 255;

	protected function exportState(): array
	{
		return [
			'toolbar' => $this->toolbar,
			'folder' => $this->folder,
			'limit' => $this->limit,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('toolbar', $state)) {
			$this->toolbar = PlainData::requireArray($state, 'toolbar', static::class);
		}
		if (array_key_exists('folder', $state)) {
			$this->folder = PlainData::requireString($state, 'folder', static::class);
		}
		if (array_key_exists('limit', $state)) {
			$this->limit = PlainData::requireInt($state, 'limit', static::class);
		}
	}

	/**
	 * @param array<array-key, mixed> $toolbar
	 */
	public function toolbar(array $toolbar): static
	{
		$this->assertMutable('toolbar');
		$this->toolbar = PlainData::sanitizeArray($toolbar, static::class . '.toolbar');

		return $this;
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getToolbar(): array
	{
		return $this->toolbar;
	}

	public function folder(string $folder): static
	{
		$this->assertMutable('folder');
		$this->folder = $folder;

		return $this;
	}

	public function getFolder(): string
	{
		return $this->folder;
	}

	public function limit(int $limit): static
	{
		$this->assertMutable('limit');
		$this->limit = $limit;

		return $this;
	}

	public function getLimit(): int
	{
		return $this->limit;
	}
}
