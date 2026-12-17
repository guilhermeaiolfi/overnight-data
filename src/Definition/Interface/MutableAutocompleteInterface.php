<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableAutocompleteInterface extends AutocompleteInterface implements MutableDefinitionInterface
{
	use MutableInterfaceTrait;

	public function placeholder(?string $placeholder): static
	{
		$this->placeholder = $placeholder;

		return $this;
	}

	public function trigger(string $trigger): static
	{
		$this->trigger = $trigger;

		return $this;
	}

	public function rate(int $rate): static
	{
		$this->rate = $rate;

		return $this;
	}

	public function url(?string $url): static
	{
		$this->url = $url;

		return $this;
	}

	public function textPath(?string $textPath): static
	{
		$this->textPath = $textPath;

		return $this;
	}

	public function valuePath(?string $valuePath): static
	{
		$this->valuePath = $valuePath;

		return $this;
	}

	public function resultPath(?string $resultPath): static
	{
		$this->resultPath = $resultPath;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return AutocompleteInterface::class;
	}
}
