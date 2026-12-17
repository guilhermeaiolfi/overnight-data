<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

class ManyToOneInterface extends AbstractInterface
{
	protected static function optionSchema(): array
	{
		return [
			'template' => ['?string', null],
			'allow_creation' => ['bool', false],
			'allow_selection' => ['bool', false],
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

	public function allowCreation(bool $allowCreation): static
	{
		return $this->set('allow_creation', $allowCreation);
	}

	public function isAllowCreation(): bool
	{
		return $this->getBool('allow_creation');
	}

	public function allowSelection(bool $allowSelection): static
	{
		return $this->set('allow_selection', $allowSelection);
	}

	public function isAllowSelection(): bool
	{
		return $this->getBool('allow_selection');
	}
}
