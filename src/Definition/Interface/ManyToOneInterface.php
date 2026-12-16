<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class ManyToOneInterface extends AbstractInterface
{
	private ?string $template = null;

	private bool $allowCreation = false;

	private bool $allowSelection = false;

	protected function exportState(): array
	{
		return [
			'template' => $this->template,
			'allow_creation' => $this->allowCreation,
			'allow_selection' => $this->allowSelection,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('template', $state)) {
			$this->template = PlainData::requireNullableString($state, 'template', static::class);
		}
		if (array_key_exists('allow_creation', $state)) {
			$this->allowCreation = PlainData::requireBool($state, 'allow_creation', static::class);
		}
		if (array_key_exists('allow_selection', $state)) {
			$this->allowSelection = PlainData::requireBool($state, 'allow_selection', static::class);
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

	public function allowCreation(bool $allowCreation): static
	{
		$this->assertMutable('allowCreation');
		$this->allowCreation = $allowCreation;

		return $this;
	}

	public function isAllowCreation(): bool
	{
		return $this->allowCreation;
	}

	public function allowSelection(bool $allowSelection): static
	{
		$this->assertMutable('allowSelection');
		$this->allowSelection = $allowSelection;

		return $this;
	}

	public function isAllowSelection(): bool
	{
		return $this->allowSelection;
	}
}
