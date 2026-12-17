<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableFormattedJSONDisplay extends FormattedJSONDisplay implements MutableDefinitionInterface
{
	use MutableDisplayTrait;

	public function template(?string $template): static
	{
		$this->template = $template;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return FormattedJSONDisplay::class;
	}
}
