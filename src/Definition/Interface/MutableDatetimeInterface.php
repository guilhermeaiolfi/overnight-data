<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableDatetimeInterface extends DatetimeInterface implements MutableDefinitionInterface
{
	use MutableInterfaceTrait;

	public function use24hFormat(bool $use24hFormat): static
	{
		$this->use24hFormat = $use24hFormat;

		return $this;
	}

	public function includeSeconds(bool $includeSeconds): static
	{
		$this->includeSeconds = $includeSeconds;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return DatetimeInterface::class;
	}
}
