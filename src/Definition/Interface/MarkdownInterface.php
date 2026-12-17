<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

class MarkdownInterface extends AbstractInterface
{
	protected static function optionSchema(): array
	{
		return [
			'toolbar' => ['array', []],
			'view' => ['string', 'editor'],
			'folder' => ['string', 'root'],
			'limit' => ['int', 255],
			'custom_syntax' => ['array', []],
		];
	}

	/**
	 * @param array<array-key, mixed> $toolbar
	 */
	public function toolbar(array $toolbar): static
	{
		return $this->set('toolbar', $toolbar);
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getToolbar(): array
	{
		return $this->getArray('toolbar');
	}

	public function folder(string $folder): static
	{
		return $this->set('folder', $folder);
	}

	public function getFolder(): string
	{
		return $this->getString('folder', 'root');
	}

	public function limit(int $limit): static
	{
		return $this->set('limit', $limit);
	}

	public function getLimit(): int
	{
		return $this->getInt('limit', 255);
	}

	public function view(string $view): static
	{
		return $this->set('view', $view);
	}

	public function getView(): string
	{
		return $this->getString('view', 'editor');
	}

	/**
	 * @param array<array-key, mixed> $customSyntax
	 */
	public function customSyntax(array $customSyntax): static
	{
		return $this->set('custom_syntax', $customSyntax);
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getCustomSyntax(): array
	{
		return $this->getArray('custom_syntax');
	}
}
