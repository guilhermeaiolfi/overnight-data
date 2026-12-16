<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\Internal\PlainData;

class FormattedJSONDisplay extends RawDisplay
{
	private ?string $template = null;

	protected function exportState(): array
	{
		return array_merge(parent::exportState(), [
			'template' => $this->template,
		]);
	}

	protected function hydrateState(array $state): void
	{
		parent::hydrateState($state);

		if (array_key_exists('template', $state)) {
			$this->template = PlainData::requireNullableString($state, 'template', static::class);
		}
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
