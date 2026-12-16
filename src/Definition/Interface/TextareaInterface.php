<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class TextareaInterface extends AbstractInterface
{
	private bool $trim = false;

	private ?string $placeholder = null;

	private int $limit = 255;

	protected function exportState(): array
	{
		return [
			'trim' => $this->trim,
			'placeholder' => $this->placeholder,
			'limit' => $this->limit,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('trim', $state)) {
			$this->trim = PlainData::requireBool($state, 'trim', static::class);
		}
		if (array_key_exists('placeholder', $state)) {
			$this->placeholder = PlainData::requireNullableString($state, 'placeholder', static::class);
		}
		if (array_key_exists('limit', $state)) {
			$this->limit = PlainData::requireInt($state, 'limit', static::class);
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

	public function trim(bool $trim): static
	{
		$this->assertMutable('trim');
		$this->trim = $trim;

		return $this;
	}

	public function getTrim(): bool
	{
		return $this->trim;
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
}
