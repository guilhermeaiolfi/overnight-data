<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableMapInterface extends MapInterface implements MutableDefinitionInterface
{
	use MutableInterfaceTrait;

	public function defaultView(?string $defaultView): static
	{
		$this->defaultView = $defaultView;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return MapInterface::class;
	}
}
