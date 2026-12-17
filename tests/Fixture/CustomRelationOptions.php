<?php

declare(strict_types=1);

namespace Tests\ON\Data\Fixture;

use ON\Data\Support\DefinitionNode;

class CustomRelationOptions extends DefinitionNode
{
	protected string $strategy = 'default';

	/** @var array<array-key, mixed> */
	protected array $flags = [];

	protected function exportState(): array
	{
		return [
			'strategy' => $this->strategy,
			'flags' => $this->flags,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (isset($state['strategy']) && is_string($state['strategy'])) {
			$this->strategy = $state['strategy'];
		}
		if (isset($state['flags']) && is_array($state['flags'])) {
			$this->flags = self::sanitizePlainDataArray($state['flags'], 'options.flags');
		}
	}

	public function getStrategy(): string
	{
		return $this->strategy;
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getFlags(): array
	{
		return $this->flags;
	}
}
