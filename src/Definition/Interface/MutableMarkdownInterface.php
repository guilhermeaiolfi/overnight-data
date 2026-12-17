<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\MutableDefinitionInterface;

class MutableMarkdownInterface extends MarkdownInterface implements MutableDefinitionInterface
{
	use MutableInterfaceTrait;

	/**
	 * @param array<array-key, mixed> $toolbar
	 */
	public function toolbar(array $toolbar): static
	{
		$this->toolbar = PlainData::sanitizeArray($toolbar, static::class . '.toolbar');

		return $this;
	}

	public function folder(string $folder): static
	{
		$this->folder = $folder;

		return $this;
	}

	public function limit(int $limit): static
	{
		$this->limit = $limit;

		return $this;
	}

	public function view(string $view): static
	{
		$this->view = $view;

		return $this;
	}

	/**
	 * @param array<array-key, mixed> $customSyntax
	 */
	public function customSyntax(array $customSyntax): static
	{
		$this->customSyntax = PlainData::sanitizeArray($customSyntax, static::class . '.custom_syntax');

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return MarkdownInterface::class;
	}
}
