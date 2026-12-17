<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

class MapInterface extends AbstractInterface
{
	protected static function optionSchema(): array
	{
		return [
			'default_view' => ['?string', null],
		];
	}

	public function defaultView(?string $defaultView): static
	{
		return $this->set('default_view', $defaultView);
	}

	public function getDefaultView(): ?string
	{
		return $this->getNullableString('default_view');
	}
}
