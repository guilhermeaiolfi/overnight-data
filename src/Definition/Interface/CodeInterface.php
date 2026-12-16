<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class CodeInterface extends AbstractInterface
{
	private bool $lineNumbers = false;

	private bool $wrapping = false;

	private ?string $language = null;

	private ?string $template = null;

	private int $limit = 255;

	protected function exportState(): array
	{
		return [
			'line_numbers' => $this->lineNumbers,
			'wrapping' => $this->wrapping,
			'language' => $this->language,
			'template' => $this->template,
			'limit' => $this->limit,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('line_numbers', $state)) {
			$this->lineNumbers = PlainData::requireBool($state, 'line_numbers', static::class);
		}
		if (array_key_exists('wrapping', $state)) {
			$this->wrapping = PlainData::requireBool($state, 'wrapping', static::class);
		}
		if (array_key_exists('language', $state)) {
			$this->language = PlainData::requireNullableString($state, 'language', static::class);
		}
		if (array_key_exists('template', $state)) {
			$this->template = PlainData::requireNullableString($state, 'template', static::class);
		}
		if (array_key_exists('limit', $state)) {
			$this->limit = PlainData::requireInt($state, 'limit', static::class);
		}
	}

	public function language(?string $language): static
	{
		$this->assertMutable('language');
		$this->language = $language;

		return $this;
	}

	public function getLanguage(): ?string
	{
		return $this->language;
	}

	public function wrapping(bool $wrapping): static
	{
		$this->assertMutable('wrapping');
		$this->wrapping = $wrapping;

		return $this;
	}

	public function isWrapping(): bool
	{
		return $this->wrapping;
	}

	public function showLineNumbers(bool $lineNumbers): static
	{
		$this->assertMutable('showLineNumbers');
		$this->lineNumbers = $lineNumbers;

		return $this;
	}

	public function shouldShowLineNumbers(): bool
	{
		return $this->lineNumbers;
	}

	public function limit(int $limit): static
	{
		$this->assertMutable('limit');
		$this->limit = $limit;

		return $this;
	}

	public function getLimit(): int
	{
		return $this->limit;
	}

	public function template(?string $template): static
	{
		$this->assertMutable('template');
		$this->template = $template;

		return $this;
	}

	public function getTemplate(): ?string
	{
		return $this->template;
	}
}
