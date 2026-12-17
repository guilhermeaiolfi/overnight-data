<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

class DropdownMultipleInterface extends AbstractInterface
{
	protected static function optionSchema(): array
	{
		return [
			'placeholder' => ['?string', null],
			'icon' => ['?string', null],
			'choices' => ['array', []],
			'allow_other' => ['bool', true],
			'allow_none' => ['bool', true],
		];
	}

	/**
	 * @param array<array-key, mixed> $choices
	 */
	public function choices(array $choices): static
	{
		return $this->set('choices', $choices);
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getChoices(): array
	{
		return $this->getArray('choices');
	}

	public function allowOther(bool $allowOther): static
	{
		return $this->set('allow_other', $allowOther);
	}

	public function isAllowOther(): bool
	{
		return $this->getBool('allow_other', true);
	}

	public function allowNone(bool $allowNone): static
	{
		return $this->set('allow_none', $allowNone);
	}

	public function isAllowNone(): bool
	{
		return $this->getBool('allow_none', true);
	}

	public function placeholder(?string $placeholder): static
	{
		return $this->set('placeholder', $placeholder);
	}

	public function getPlaceholder(): ?string
	{
		return $this->getNullableString('placeholder');
	}

	public function icon(?string $icon): static
	{
		return $this->set('icon', $icon);
	}

	public function getIcon(): ?string
	{
		return $this->getNullableString('icon');
	}
}
