<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class TagsInterface extends AbstractInterface
{
	public const WHITESPACE_REMOVE = 1;
	public const WHITESPACE_REPLACE_WITH_HYPHEN = 2;
	public const WHITESPACE_REPLACE_WITH_UNDERSCORE = 3;

	public const CAPITALIZATION_CONVERT_UPPERCASE = 1;
	public const CAPITALIZATION_CONVERT_LOWERCASE = 2;

	/** @var array<array-key, mixed> */
	protected array $presetTags = [];

	protected bool $allowOther = false;

	protected bool $az = false;

	protected ?int $whitespace = null;

	protected ?int $capitalization = null;

	protected ?string $placeholder = null;

	protected function exportState(): array
	{
		return [
			'preset_tags' => $this->presetTags,
			'allow_other' => $this->allowOther,
			'az' => $this->az,
			'whitespace' => $this->whitespace,
			'capitalization' => $this->capitalization,
			'placeholder' => $this->placeholder,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('preset_tags', $state)) {
			$this->presetTags = PlainData::requireArray($state, 'preset_tags', static::class);
		}
		if (array_key_exists('allow_other', $state)) {
			$this->allowOther = PlainData::requireBool($state, 'allow_other', static::class);
		}
		if (array_key_exists('az', $state)) {
			$this->az = PlainData::requireBool($state, 'az', static::class);
		}
		if (array_key_exists('whitespace', $state)) {
			$this->whitespace = PlainData::requireNullableInt($state, 'whitespace', static::class);
		}
		if (array_key_exists('capitalization', $state)) {
			$this->capitalization = PlainData::requireNullableInt($state, 'capitalization', static::class);
		}
		if (array_key_exists('placeholder', $state)) {
			$this->placeholder = PlainData::requireNullableString($state, 'placeholder', static::class);
		}
	}

	public function getWhitespace(): ?int
	{
		return $this->whitespace;
	}

	public function getCapitalization(): ?int
	{
		return $this->capitalization;
	}

	public function isAllowOther(): bool
	{
		return $this->allowOther;
	}

	public function isAZ(): bool
	{
		return $this->az;
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getPresetTags(): array
	{
		return $this->presetTags;
	}

	public function getPlaceholder(): ?string
	{
		return $this->placeholder;
	}
}
