<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\MutableDefinitionInterface;

class MutableTagsInterface extends TagsInterface implements MutableDefinitionInterface
{
	use MutableInterfaceTrait;

	public function whitespace(?int $whitespace): static
	{
		$this->whitespace = $whitespace;

		return $this;
	}

	public function capitalization(?int $capitalization): static
	{
		$this->capitalization = $capitalization;

		return $this;
	}

	public function allowOther(bool $allowOther): static
	{
		$this->allowOther = $allowOther;

		return $this;
	}

	public function az(bool $az): static
	{
		$this->az = $az;

		return $this;
	}

	/**
	 * @param array<array-key, mixed> $tags
	 */
	public function presetTags(array $tags): static
	{
		$this->presetTags = PlainData::sanitizeArray($tags, static::class . '.preset_tags');

		return $this;
	}

	public function placeholder(?string $placeholder): static
	{
		$this->placeholder = $placeholder;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return TagsInterface::class;
	}
}
