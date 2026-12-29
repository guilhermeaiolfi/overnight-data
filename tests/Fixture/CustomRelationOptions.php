<?php

declare(strict_types=1);

namespace Tests\ON\Data\Fixture;

use LogicException;
use ON\Data\Definition\DefinitionNode;

final class CustomRelationOptions extends DefinitionNode
{
	public function strategy(string $strategy): self
	{
		return $this->set('strategy', $strategy);
	}

	public function getStrategy(): string
	{
		return $this->getString('strategy', 'default');
	}

	/**
	 * @param array<string, mixed> $flags
	 */
	public function flags(array $flags): self
	{
		return $this->set('flags', $flags);
	}

	/**
	 * @return array<array-key, mixed>
	 */
	public function getFlags(): array
	{
		return $this->getArray('flags');
	}

	public function end(): CustomOwnedRelation
	{
		$owner = $this->owner();

		return $owner instanceof CustomOwnedRelation
			? $owner
			: throw new LogicException('Custom relation options owner is invalid.');
	}
}
