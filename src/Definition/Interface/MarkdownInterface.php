<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class MarkdownInterface extends AbstractInterface
{
	/** @var array<array-key, mixed> */
	protected array $toolbar = [];

	protected string $view = 'editor';

	protected string $folder = 'root';

	protected int $limit = 255;

	/** @var array<array-key, mixed> */
	protected array $customSyntax = [];

	protected function exportState(): array
	{
		return [
			'toolbar' => $this->toolbar,
			'view' => $this->view,
			'folder' => $this->folder,
			'limit' => $this->limit,
			'custom_syntax' => $this->customSyntax,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('toolbar', $state)) {
			$this->toolbar = PlainData::requireArray($state, 'toolbar', static::class);
		}
		if (array_key_exists('view', $state)) {
			$this->view = PlainData::requireString($state, 'view', static::class);
		}
		if (array_key_exists('folder', $state)) {
			$this->folder = PlainData::requireString($state, 'folder', static::class);
		}
		if (array_key_exists('limit', $state)) {
			$this->limit = PlainData::requireInt($state, 'limit', static::class);
		}
		if (array_key_exists('custom_syntax', $state)) {
			$this->customSyntax = PlainData::requireArray($state, 'custom_syntax', static::class);
		}
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getToolbar(): array
	{
		return $this->toolbar;
	}

	public function getFolder(): string
	{
		return $this->folder;
	}

	public function getLimit(): int
	{
		return $this->limit;
	}

	public function getView(): string
	{
		return $this->view;
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getCustomSyntax(): array
	{
		return $this->customSyntax;
	}
}
