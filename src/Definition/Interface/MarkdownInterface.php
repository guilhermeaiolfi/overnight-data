<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class MarkdownInterface extends AbstractInterface
{
	/** @var array<array-key, mixed> */
	private array $toolbar = [];

	private string $view = 'editor';

	private string $folder = 'root';

	private int $limit = 255;

	/** @var array<array-key, mixed> */
	private array $customSyntax = [];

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

	public function view(string $view): static
	{
		$this->assertMutable('view');
		$this->view = $view;

		return $this;
	}

	public function getView(): string
	{
		return $this->view;
	}

	/**
	 * @param array<array-key, mixed> $customSyntax
	 */
	public function customSyntax(array $customSyntax): static
	{
		$this->assertMutable('customSyntax');
		$this->customSyntax = PlainData::sanitizeArray($customSyntax, static::class . '.custom_syntax');

		return $this;
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getCustomSyntax(): array
	{
		return $this->customSyntax;
	}
}
