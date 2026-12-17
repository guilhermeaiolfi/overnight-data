<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableRepeaterInterface extends RepeaterInterface implements MutableDefinitionInterface
{
	use MutableInterfaceTrait;

	public function template(?string $template): static
	{
		$this->template = $template;

		return $this;
	}

	public function createNewLabel(?string $label): static
	{
		$this->createNewLabel = $label;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return RepeaterInterface::class;
	}
}
