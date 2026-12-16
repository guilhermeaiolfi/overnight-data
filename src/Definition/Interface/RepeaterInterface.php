<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class RepeaterInterface extends AbstractInterface
{
	private ?string $template = null;

	private ?string $createNewLabel = null;

	protected function exportState(): array
	{
		return [
			'template' => $this->template,
			'create_new_label' => $this->createNewLabel,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('template', $state)) {
			$this->template = PlainData::requireNullableString($state, 'template', static::class);
		}
		if (array_key_exists('create_new_label', $state)) {
			$this->createNewLabel = PlainData::requireNullableString($state, 'create_new_label', static::class);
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

	public function createNewLabel(?string $label): static
	{
		$this->assertMutable('createNewLabel');
		$this->createNewLabel = $label;

		return $this;
	}

	public function getCreateNewLabel(): ?string
	{
		return $this->createNewLabel;
	}
}
