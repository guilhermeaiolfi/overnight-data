<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableRelatedDisplay extends RelatedDisplay implements MutableDefinitionInterface
{
	use MutableDisplayTrait;

	public function template(?string $template): static
	{
		$this->template = $template;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return RelatedDisplay::class;
	}
}
