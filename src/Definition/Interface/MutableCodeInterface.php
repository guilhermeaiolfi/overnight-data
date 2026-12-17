<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableCodeInterface extends CodeInterface implements MutableDefinitionInterface
{
	use MutableInterfaceTrait;

	public function language(?string $language): static
	{
		$this->language = $language;

		return $this;
	}

	public function wrapping(bool $wrapping): static
	{
		$this->wrapping = $wrapping;

		return $this;
	}

	public function showLineNumbers(bool $lineNumbers): static
	{
		$this->lineNumbers = $lineNumbers;

		return $this;
	}

	public function limit(int $limit): static
	{
		$this->limit = $limit;

		return $this;
	}

	public function template(?string $template): static
	{
		$this->template = $template;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return CodeInterface::class;
	}
}
