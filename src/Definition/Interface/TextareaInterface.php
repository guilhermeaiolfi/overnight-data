<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

class TextareaInterface extends AbstractInterface
{
	protected static function optionSchema(): array
	{
		return [
			'trim' => ['bool', false],
			'placeholder' => ['?string', null],
			'limit' => ['int', 255],
		];
	}

	public function placeholder(?string $placeholder): static
	{
		return $this->set('placeholder', $placeholder);
	}

	public function getPlaceholder(): ?string
	{
		return $this->getNullableString('placeholder');
	}

	public function trim(bool $trim): static
	{
		return $this->set('trim', $trim);
	}

	public function getTrim(): bool
	{
		return $this->getBool('trim');
	}

	public function limit(int $limit): static
	{
		return $this->set('limit', $limit);
	}

	public function getLimit(): int
	{
		return $this->getInt('limit', 255);
	}
}
