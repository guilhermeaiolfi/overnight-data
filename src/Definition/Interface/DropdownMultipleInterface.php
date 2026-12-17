<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class DropdownMultipleInterface extends AbstractInterface
{
	protected ?string $placeholder = null;

	protected ?string $icon = null;

	/** @var array<array-key, mixed> */
	protected array $choices = [];

	protected bool $allowOther = true;

	protected bool $allowNone = true;

	protected function exportState(): array
	{
		return [
			'placeholder' => $this->placeholder,
			'icon' => $this->icon,
			'choices' => $this->choices,
			'allow_other' => $this->allowOther,
			'allow_none' => $this->allowNone,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('placeholder', $state)) {
			$this->placeholder = PlainData::requireNullableString($state, 'placeholder', static::class);
		}
		if (array_key_exists('icon', $state)) {
			$this->icon = PlainData::requireNullableString($state, 'icon', static::class);
		}
		if (array_key_exists('choices', $state)) {
			$this->choices = PlainData::requireArray($state, 'choices', static::class);
		}
		if (array_key_exists('allow_other', $state)) {
			$this->allowOther = PlainData::requireBool($state, 'allow_other', static::class);
		}
		if (array_key_exists('allow_none', $state)) {
			$this->allowNone = PlainData::requireBool($state, 'allow_none', static::class);
		}
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getChoices(): array
	{
		return $this->choices;
	}

	public function isAllowOther(): bool
	{
		return $this->allowOther;
	}

	public function isAllowNone(): bool
	{
		return $this->allowNone;
	}

	public function getPlaceholder(): ?string
	{
		return $this->placeholder;
	}

	public function getIcon(): ?string
	{
		return $this->icon;
	}
}
