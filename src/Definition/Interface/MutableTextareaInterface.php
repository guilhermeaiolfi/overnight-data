<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableTextareaInterface extends TextareaInterface implements MutableDefinitionInterface
{
	use MutableInterfaceTrait;

	public function placeholder(?string $placeholder): static
	{
		$this->placeholder = $placeholder;

		return $this;
	}

	public function trim(bool $trim): static
	{
		$this->trim = $trim;

		return $this;
	}

	public function limit(int $limit): static
	{
		$this->limit = $limit;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return TextareaInterface::class;
	}
}
