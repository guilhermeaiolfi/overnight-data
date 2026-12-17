<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class TextareaInterface extends AbstractInterface
{
	protected bool $trim = false;

	protected ?string $placeholder = null;

	protected int $limit = 255;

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

	public function getPlaceholder(): ?string
	{
		return $this->placeholder;
	}

	public function getTrim(): bool
	{
		return $this->trim;
	}

	public function getLimit(): int
	{
		return $this->limit;
	}
}
