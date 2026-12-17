<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

class AutocompleteInterface extends AbstractInterface
{
	protected static function optionSchema(): array
	{
		return [
			'trigger' => ['string', 'throttle'],
			'rate' => ['int', 500],
			'placeholder' => ['?string', null],
			'url' => ['?string', null],
			'text_path' => ['?string', null],
			'value_path' => ['?string', null],
			'result_path' => ['?string', null],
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

	public function trigger(string $trigger): static
	{
		return $this->set('trigger', $trigger);
	}

	public function getTrigger(): string
	{
		return $this->getString('trigger', 'throttle');
	}

	public function rate(int $rate): static
	{
		return $this->set('rate', $rate);
	}

	public function getRate(): int
	{
		return $this->getInt('rate', 500);
	}

	public function url(?string $url): static
	{
		return $this->set('url', $url);
	}

	public function getUrl(): ?string
	{
		return $this->getNullableString('url');
	}

	public function textPath(?string $textPath): static
	{
		return $this->set('text_path', $textPath);
	}

	public function getTextPath(): ?string
	{
		return $this->getNullableString('text_path');
	}

	public function valuePath(?string $valuePath): static
	{
		return $this->set('value_path', $valuePath);
	}

	public function getValuePath(): ?string
	{
		return $this->getNullableString('value_path');
	}

	public function resultPath(?string $resultPath): static
	{
		return $this->set('result_path', $resultPath);
	}

	public function getResultPath(): ?string
	{
		return $this->getNullableString('result_path');
	}
}
