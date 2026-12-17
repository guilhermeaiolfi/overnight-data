<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableManyToOneInterface extends ManyToOneInterface implements MutableDefinitionInterface
{
	use MutableInterfaceTrait;

	public function template(?string $template): static
	{
		$this->template = $template;

		return $this;
	}

	public function allowCreation(bool $allowCreation): static
	{
		$this->allowCreation = $allowCreation;

		return $this;
	}

	public function allowSelection(bool $allowSelection): static
	{
		$this->allowSelection = $allowSelection;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return ManyToOneInterface::class;
	}
}
