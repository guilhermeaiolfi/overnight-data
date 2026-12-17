<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

class ImageInterface extends AbstractInterface
{
	protected static function optionSchema(): array
	{
		return [
			'rootFolder' => ['?string', null],
		];
	}

	public function rootFolder(?string $rootFolder): static
	{
		return $this->set('rootFolder', $rootFolder);
	}

	public function getRootFolder(): ?string
	{
		return $this->getNullableString('rootFolder');
	}
}
