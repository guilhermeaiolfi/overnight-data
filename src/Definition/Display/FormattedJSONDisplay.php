<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

class FormattedJSONDisplay extends RawDisplay
{
	protected static function optionSchema(): array
	{
		return parent::optionSchema() + [
			'template' => ['?string', null],
		];
	}

	public function template(?string $template): static
	{
		return $this->set('template', $template);
	}

	public function getTemplate(): ?string
	{
		return $this->getNullableString('template');
	}
}
