<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

class RepeaterInterface extends AbstractInterface
{
	protected static function optionSchema(): array
	{
		return [
			'template' => ['?string', null],
			'create_new_label' => ['?string', null],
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

	public function createNewLabel(?string $label): static
	{
		return $this->set('create_new_label', $label);
	}

	public function getCreateNewLabel(): ?string
	{
		return $this->getNullableString('create_new_label');
	}
}
