<?php

declare(strict_types=1);

namespace ON\Data\Definition\Widget;

class Map extends AbstractWidget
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
