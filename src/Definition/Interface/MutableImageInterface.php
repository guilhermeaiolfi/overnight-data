<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableImageInterface extends ImageInterface implements MutableDefinitionInterface
{
	use MutableInterfaceTrait;

	public function rootFolder(?string $rootFolder): static
	{
		$this->rootFolder = $rootFolder;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return ImageInterface::class;
	}
}
