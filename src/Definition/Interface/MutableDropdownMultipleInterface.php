<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\MutableDefinitionInterface;

class MutableDropdownMultipleInterface extends DropdownMultipleInterface implements MutableDefinitionInterface
{
	use MutableInterfaceTrait;

	/**
	 * @param array<array-key, mixed> $choices
	 */
	public function choices(array $choices): static
	{
		$this->choices = PlainData::sanitizeArray($choices, static::class . '.choices');

		return $this;
	}

	public function allowOther(bool $allowOther): static
	{
		$this->allowOther = $allowOther;

		return $this;
	}

	public function allowNone(bool $allowNone): static
	{
		$this->allowNone = $allowNone;

		return $this;
	}

	public function placeholder(?string $placeholder): static
	{
		$this->placeholder = $placeholder;

		return $this;
	}

	public function icon(?string $icon): static
	{
		$this->icon = $icon;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return DropdownMultipleInterface::class;
	}
}
