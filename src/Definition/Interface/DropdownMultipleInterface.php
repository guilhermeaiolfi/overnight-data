<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class DropdownMultipleInterface extends AbstractInterface
{
	private ?string $placeholder = null;

	private ?string $icon = null;

	/** @var array<array-key, mixed> */
	private array $choices = [];

	private bool $allowOther = true;

	private bool $allowNone = true;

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
	 * @param array<array-key, mixed> $choices
	 */
	public function choices(array $choices): static
	{
		$this->assertMutable('choices');
		$this->choices = PlainData::sanitizeArray($choices, static::class . '.choices');

		return $this;
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getChoices(): array
	{
		return $this->choices;
	}

	public function allowOther(bool $allowOther): static
	{
		$this->assertMutable('allowOther');
		$this->allowOther = $allowOther;

		return $this;
	}

	public function isAllowOther(): bool
	{
		return $this->allowOther;
	}

	public function allowNone(bool $allowNone): static
	{
		$this->assertMutable('allowNone');
		$this->allowNone = $allowNone;

		return $this;
	}

	public function isAllowNone(): bool
	{
		return $this->allowNone;
	}

	public function placeholder(?string $placeholder): static
	{
		$this->assertMutable('placeholder');
		$this->placeholder = $placeholder;

		return $this;
	}

	public function getPlaceholder(): ?string
	{
		return $this->placeholder;
	}

	public function icon(?string $icon): static
	{
		$this->assertMutable('icon');
		$this->icon = $icon;

		return $this;
	}

	public function getIcon(): ?string
	{
		return $this->icon;
	}
}
