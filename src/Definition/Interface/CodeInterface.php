<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

class CodeInterface extends AbstractInterface
{
	protected static function optionSchema(): array
	{
		return [
			'line_numbers' => ['bool', false],
			'wrapping' => ['bool', false],
			'language' => ['?string', null],
			'template' => ['?string', null],
			'limit' => ['int', 255],
		];
	}

	public function language(?string $language): static
	{
		return $this->set('language', $language);
	}

	public function getLanguage(): ?string
	{
		return $this->getNullableString('language');
	}

	public function wrapping(bool $wrapping): static
	{
		return $this->set('wrapping', $wrapping);
	}

	public function isWrapping(): bool
	{
		return $this->getBool('wrapping');
	}

	public function showLineNumbers(bool $lineNumbers): static
	{
		return $this->set('line_numbers', $lineNumbers);
	}

	public function shouldShowLineNumbers(): bool
	{
		return $this->getBool('line_numbers');
	}

	public function limit(int $limit): static
	{
		return $this->set('limit', $limit);
	}

	public function getLimit(): int
	{
		return $this->getInt('limit', 255);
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
