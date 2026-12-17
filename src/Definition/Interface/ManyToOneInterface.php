<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class ManyToOneInterface extends AbstractInterface
{
	protected ?string $template = null;

	protected bool $allowCreation = false;

	protected bool $allowSelection = false;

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

	public function getTemplate(): ?string
	{
		return $this->template;
	}

	public function isAllowCreation(): bool
	{
		return $this->allowCreation;
	}

	public function isAllowSelection(): bool
	{
		return $this->allowSelection;
	}
}
