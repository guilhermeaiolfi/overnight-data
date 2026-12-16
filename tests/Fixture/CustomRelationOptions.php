<?php

declare(strict_types=1);

namespace Tests\ON\Data\Fixture;

use LogicException;
use ON\Data\Support\DefinitionNode;

final class CustomRelationOptions extends DefinitionNode
{
	private string $strategy = 'default';

	/** @var array<array-key, mixed> */
	private array $flags = [];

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

	public function strategy(string $strategy): self
	{
		$this->assertMutable('strategy');
		$this->strategy = $strategy;

		return $this;
	}

	public function getStrategy(): string
	{
		return $this->strategy;
	}

	/**
	 * @param array<array-key, mixed> $flags
	 */
	public function flags(array $flags): self
	{
		$this->assertMutable('flags');
		$this->flags = self::sanitizePlainDataArray($flags, 'options.flags');

		return $this;
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getFlags(): array
	{
		return $this->flags;
	}

	public function end(): CustomOwnedRelation
	{
		$owner = $this->owner();

		return $owner instanceof CustomOwnedRelation
			? $owner
			: throw new LogicException('Custom relation options owner is invalid.');
	}
}
