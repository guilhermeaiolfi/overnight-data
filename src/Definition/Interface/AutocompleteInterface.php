<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class AutocompleteInterface extends AbstractInterface
{
	private string $trigger = 'throttle';

	private int $rate = 500;

	private ?string $placeholder = null;

	private ?string $url = null;

	private ?string $textPath = null;

	private ?string $valuePath = null;

	private ?string $resultPath = null;

	protected function exportState(): array
	{
		return [
			'trigger' => $this->trigger,
			'rate' => $this->rate,
			'placeholder' => $this->placeholder,
			'url' => $this->url,
			'text_path' => $this->textPath,
			'value_path' => $this->valuePath,
			'result_path' => $this->resultPath,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('trigger', $state)) {
			$this->trigger = PlainData::requireString($state, 'trigger', static::class);
		}
		if (array_key_exists('rate', $state)) {
			$this->rate = PlainData::requireInt($state, 'rate', static::class);
		}
		if (array_key_exists('placeholder', $state)) {
			$this->placeholder = PlainData::requireNullableString($state, 'placeholder', static::class);
		}
		if (array_key_exists('url', $state)) {
			$this->url = PlainData::requireNullableString($state, 'url', static::class);
		}
		if (array_key_exists('text_path', $state)) {
			$this->textPath = PlainData::requireNullableString($state, 'text_path', static::class);
		}
		if (array_key_exists('value_path', $state)) {
			$this->valuePath = PlainData::requireNullableString($state, 'value_path', static::class);
		}
		if (array_key_exists('result_path', $state)) {
			$this->resultPath = PlainData::requireNullableString($state, 'result_path', static::class);
		}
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

	public function trigger(string $trigger): static
	{
		$this->assertMutable('trigger');
		$this->trigger = $trigger;

		return $this;
	}

	public function getTrigger(): string
	{
		return $this->trigger;
	}

	public function rate(int $rate): static
	{
		$this->assertMutable('rate');
		$this->rate = $rate;

		return $this;
	}

	public function getRate(): int
	{
		return $this->rate;
	}

	public function url(?string $url): static
	{
		$this->assertMutable('url');
		$this->url = $url;

		return $this;
	}

	public function getUrl(): ?string
	{
		return $this->url;
	}

	public function textPath(?string $textPath): static
	{
		$this->assertMutable('textPath');
		$this->textPath = $textPath;

		return $this;
	}

	public function getTextPath(): ?string
	{
		return $this->textPath;
	}

	public function valuePath(?string $valuePath): static
	{
		$this->assertMutable('valuePath');
		$this->valuePath = $valuePath;

		return $this;
	}

	public function getValuePath(): ?string
	{
		return $this->valuePath;
	}

	public function resultPath(?string $resultPath): static
	{
		$this->assertMutable('resultPath');
		$this->resultPath = $resultPath;

		return $this;
	}

	public function getResultPath(): ?string
	{
		return $this->resultPath;
	}
}
