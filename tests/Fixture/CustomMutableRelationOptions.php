<?php

declare(strict_types=1);

namespace Tests\ON\Data\Fixture;

use LogicException;
use ON\Data\Definition\MutableDefinitionInterface;

final class CustomMutableRelationOptions extends CustomRelationOptions implements MutableDefinitionInterface
{
	public function strategy(string $strategy): self
	{
		$this->strategy = $strategy;

		return $this;
	}

	/**
	 * @param array<array-key, mixed> $flags
	 */
	public function flags(array $flags): self
	{
		$this->flags = self::sanitizePlainDataArray($flags, 'options.flags');

		return $this;
	}

	public function end(): CustomMutableOwnedRelation
	{
		$owner = $this->owner();

		return $owner instanceof CustomMutableOwnedRelation
			? $owner
			: throw new LogicException('Custom relation options owner is invalid.');
	}

	public function getRuntimeClass(): string
	{
		return CustomRelationOptions::class;
	}
}
