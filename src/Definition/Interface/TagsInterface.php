<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

class TagsInterface extends AbstractInterface
{
	public const int WHITESPACE_REMOVE = 1;

	public const int WHITESPACE_REPLACE_WITH_HYPHEN = 2;

	public const int WHITESPACE_REPLACE_WITH_UNDERSCORE = 3;

	public const int CAPITALIZATION_CONVERT_UPPERCASE = 1;

	public const int CAPITALIZATION_CONVERT_LOWERCASE = 2;

	protected static function optionSchema(): array
	{
		return [
			'preset_tags' => ['array', []],
			'allow_other' => ['bool', false],
			'az' => ['bool', false],
			'whitespace' => ['?int', null],
			'capitalization' => ['?int', null],
			'placeholder' => ['?string', null],
		];
	}

	public function whitespace(?int $whitespace): static
	{
		return $this->set('whitespace', $whitespace);
	}

	public function getWhitespace(): ?int
	{
		return $this->getNullableInt('whitespace');
	}

	public function capitalization(?int $capitalization): static
	{
		return $this->set('capitalization', $capitalization);
	}

	public function getCapitalization(): ?int
	{
		return $this->getNullableInt('capitalization');
	}

	public function allowOther(bool $allowOther): static
	{
		return $this->set('allow_other', $allowOther);
	}

	public function isAllowOther(): bool
	{
		return $this->getBool('allow_other');
	}

	public function az(bool $az): static
	{
		return $this->set('az', $az);
	}

	public function isAZ(): bool
	{
		return $this->getBool('az');
	}

	/**
	 * @param array<array-key, mixed> $tags
	 */
	public function presetTags(array $tags): static
	{
		return $this->set('preset_tags', $tags);
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getPresetTags(): array
	{
		return $this->getArray('preset_tags');
	}

	public function placeholder(?string $placeholder): static
	{
		return $this->set('placeholder', $placeholder);
	}

	public function getPlaceholder(): ?string
	{
		return $this->getNullableString('placeholder');
	}
}
